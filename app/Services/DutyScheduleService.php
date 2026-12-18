<?php

namespace App\Services;

use App\Exceptions\ScheduleConflictException;
use App\Models\DriverSchedule;
use App\Models\DutyDay;
use App\Models\Patient;
use App\Models\StaffDutySchedule;
use App\Models\User;
use App\Support\TimeFormat;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Duties of nurses, physiotherapists, doctors and caretakers with patients:
 * creating, rescheduling, attendance and the lists built from them.
 */
class DutyScheduleService
{
    public function __construct(
        private readonly TenantService $tenants,
        private readonly PatientService $patients,
        private readonly UserDirectoryService $users,
        private readonly DriverScheduleService $drivers,
        private readonly ScheduleConflictService $conflicts,
        private readonly ReferenceDataService $reference,
        private readonly WhatsAppService $whatsapp,
        private readonly PushNotificationService $push,
        private readonly FileStorageService $files,
        private readonly StaffProfilePdfService $profilePdf,
    ) {}

    /** Today's date at the center (Y-m-d). */
    public function today(): string
    {
        return $this->tenants->today();
    }

    public function findOrFail(string $id): StaffDutySchedule
    {
        return StaffDutySchedule::where('_id', $id)->firstOrFail();
    }

    /**
     * Schedule a duty, book the driver (when one is named) and notify the
     * staff member, patient and driver on WhatsApp (staff and driver also
     * get a push notification).
     *
     * @return array{duty: StaffDutySchedule, driver_schedule: ?DriverSchedule, driver_duplicate: bool}
     *
     * @throws ScheduleConflictException when $checkConflicts and the slot is taken
     */
    public function create(array $data, bool $checkConflicts = true): array
    {
        $data = $this->withLiveIn($data);
        $patient = $this->patients->findOrFail($data['patient_id'] ?? null);
        $data = $this->withServiceOf($data, $patient);

        if ($checkConflicts && ($conflict = $this->conflicts->find($data))) {
            throw new ScheduleConflictException($conflict, $this->conflicts->describe($conflict, $data));
        }

        $driver = $this->users->driverNamed($data['driver'] ?? null);

        // The duty's own service and fees win over the patient's package.
        $duty = StaffDutySchedule::create([
            ...$this->packageOf($patient),
            ...array_intersect_key($data, array_flip(StaffDutySchedule::SCHEDULE_FIELDS)),
            ...array_intersect_key($data, array_flip(['live_in', 'covers_duty_id'])),
            ...StaffDutySchedule::freshAttendance(),
        ]);

        $driverSchedule = null;
        if ($driver) {
            $driverSchedule = $this->drivers->create([
                'driver_id' => $driver->username,
                'staff_id' => $duty->staff_id,
                'address' => $patient->address,
                ...$duty->only(['date', 'end_date', 'start_time', 'end_time']),
            ]);
        }

        $this->notifyAssignment($duty, $patient, $driver, rescheduled: false);

        return [
            'duty' => $duty,
            'driver_schedule' => $driverSchedule,
            'driver_duplicate' => $driver !== null && $driverSchedule === null,
        ];
    }

    /**
     * The same shift on several date ranges (e.g. 8 am – 8 pm every day for
     * three months), one duty per day so each day is signed in and out.
     * Every range is checked for the staff member, or the patient (same
     * role), being double-booked before any is saved (the legacy endpoint
     * saved ranges until the first clash, then stopped).
     *
     * @param  list<array{start_date: string, end_date: string}>  $ranges
     * @return Collection<int, StaffDutySchedule>
     *
     * @throws ScheduleConflictException
     */
    public function createSeries(array $data, array $ranges): Collection
    {
        $patient = $this->patients->findOrFail($data['patient_id'] ?? null);
        $data = $this->withServiceOf($data, $patient);

        $duties = collect($ranges)->map(fn (array $range) => [
            ...array_intersect_key($data, array_flip(StaffDutySchedule::SCHEDULE_FIELDS)),
            'date' => $range['start_date'],
            'end_date' => $range['end_date'],
            'live_in' => false,
        ]);

        foreach ($duties as $i => $duty) {
            if ($this->conflicts->overlapsAny($duty, $duties->except($i)->all())) {
                throw new ScheduleConflictException(ScheduleConflictService::STAFF, 'Two of these shifts overlap. Shorten the shift or space the days out.');
            }
            if ($conflict = $this->conflicts->find($duty)) {
                throw new ScheduleConflictException($conflict, $this->conflicts->describe($conflict, $duty));
            }
        }

        $package = $this->packageOf($patient);
        $created = $duties->map(fn (array $duty) => StaffDutySchedule::create([
            ...$package,
            ...$duty,
            ...StaffDutySchedule::freshAttendance(),
        ]));

        $this->pushSeries($created);

        return $created;
    }

    /**
     * Move a duty to a new time or staff member. Attendance marks are
     * reset and everyone involved is told on WhatsApp.
     *
     * @throws ScheduleConflictException
     */
    public function reschedule(StaffDutySchedule $duty, array $data): StaffDutySchedule
    {
        $changes = array_intersect_key($data, array_flip([...StaffDutySchedule::SCHEDULE_FIELDS, 'live_in']));
        $changes = $this->withLiveIn([...$changes, 'role' => $changes['role'] ?? $duty->role], $duty);
        $next = [...$duty->only(StaffDutySchedule::SCHEDULE_FIELDS), ...$changes];

        if ($conflict = $this->conflicts->find($next, ignoreId: (string) $duty->getKey())) {
            throw new ScheduleConflictException($conflict, $this->conflicts->describe($conflict, $next, (string) $duty->getKey()));
        }

        $duty->update([...$changes, 'not_attended' => false, 'not_attended_reason' => '']);

        $patient = $this->patients->find($duty->patient_id);
        if ($patient) {
            $this->notifyAssignment($duty, $patient, $this->users->driverNamed($duty->driver), rescheduled: true);
        }

        return $duty;
    }

    /**
     * Start a visit. Staff may sign in from a few minutes before the start
     * time (center's local time) until the visit ends, and not while they
     * are still signed in elsewhere or on a 24-hour duty. Later than
     * `signin_late_minutes` after the start needs a reason (see
     * lateSignIn: admins are told, and half the duty or more missed means
     * half pay). A coordinator signing someone else in skips the window.
     * The time recorded is the server's, not the phone's. A 24-hour duty is
     * signed in once a day.
     *
     * @throws ValidationException
     */
    public function signIn(StaffDutySchedule $duty, array $data, bool $enforceWindow = true): void
    {
        if ($duty->live_in) {
            $this->signInDay($duty, $data, $enforceWindow);

            return;
        }
        if ($duty->not_attended) {
            $this->refuse('This duty was marked as not attended.');
        }
        if ($duty->sign_in) {
            $this->refuse('You have already signed in to this duty.');
        }

        $now = CarbonImmutable::now($this->tenants->timezone());
        $late = null;

        if ($enforceWindow) {
            [$start, $end] = $this->interval($duty);
            $from = $start->subMinutes(config('homecare.attendance.signin_early_minutes'));

            if ($now->lt($from)) {
                $this->refuse("You can sign in from {$from->format('g:i a')} on {$from->format('j M')}.");
            }
            if ($now->gte($end)) {
                $this->refuse("This duty ended at {$end->format('g:i a')} on {$end->format('j M')}. Ask your coordinator to sign you in.");
            }
            $late = $this->lateSignIn($start, $end, $now, $data, 'session');
        }

        if ($busy = $this->busyWith($duty)) {
            $this->refuse($busy);
        }

        $duty->update([
            ...$this->lateSignInFields($late),
            'sign_in' => true,
            'signin_time' => $now->format('H:i'),
            'signin_latitude' => $data['signin_latitude'] ?? null,
            'signin_longitude' => $data['signin_longitude'] ?? null,
        ]);

        if ($late) {
            $this->notifyLateSignIn($duty, $late);
        }
    }

    /**
     * A sign-in more than `signin_late_minutes` after $start needs a
     * `late_reason` (or `reason`). Returned with how late it was, and
     * whether half the duty or more ($start to $end) was missed, which
     * halves the pay for it. Null when on time.
     *
     * @return array{reason: string, start: CarbonImmutable, at: CarbonImmutable, minutes: int, half_pay: bool}|null
     *
     * @throws ValidationException
     */
    private function lateSignIn(CarbonImmutable $start, CarbonImmutable $end, CarbonImmutable $now, array $data, string $what): ?array
    {
        $until = $start->addMinutes(config('homecare.attendance.signin_late_minutes'));
        if ($now->lte($until)) {
            return null;
        }

        $minutes = (int) floor($start->diffInMinutes($now, true));
        $length = (int) round($start->diffInMinutes($end, true));
        $halfPay = $length > 0 && $minutes * 2 >= $length;

        $reason = trim((string) ($data['late_reason'] ?? $data['reason'] ?? ''));
        if ($reason === '') {
            $this->refuse("The {$what} started at {$start->format('g:i a')} on {$start->format('j M')}. To sign in after {$until->format('g:i a')}, give a reason for being late."
                .($halfPay ? ' Half the duty or more has passed, so it will be paid at half the day rate.' : ''));
        }

        return ['reason' => $reason, 'start' => $start, 'at' => $now, 'minutes' => $minutes, 'half_pay' => $halfPay];
    }

    /** What a late sign-in records on the duty (or day); clears it otherwise. */
    private function lateSignInFields(?array $late): array
    {
        return [
            'late_signin' => (bool) $late,
            'late_signin_reason' => $late['reason'] ?? null,
            'late_signin_minutes' => $late['minutes'] ?? null,
            'half_pay' => (bool) ($late['half_pay'] ?? false),
        ];
    }

    /** Push to the center's admins (and owner) that someone signed in late, and why. */
    private function notifyLateSignIn(StaffDutySchedule $duty, array $late): void
    {
        $who = $this->users->find($duty->staff_id)?->name ?: $duty->staff_id;
        $patient = $this->patients->find($duty->patient_id)?->patient_name ?? $duty->patient_id;
        $gap = $late['minutes'] >= 120 ? round($late['minutes'] / 60, 1).' hr' : "{$late['minutes']} min";

        $this->notifyAdmins(
            'Late sign-in',
            "{$who} signed in at {$patient} at {$late['at']->format('g:i a, j M')}, {$gap} after the start ({$late['start']->format('g:i a, j M')})."
                .($late['half_pay'] ? ' Half pay for this duty.' : '')." Reason: {$late['reason']}",
            ['type' => 'late_signin', 'duty_id' => (string) $duty->getKey()],
        );
    }

    /** A push to every admin of the center and its owner. */
    private function notifyAdmins(string $title, string $body, array $data): void
    {
        $this->users->withRole('admin')
            ->push($this->users->owner())
            ->filter()
            ->unique('username')
            ->each(fn (User $admin) => $this->push->notify($admin, $title, $body, $data));
    }

    /**
     * End a visit: only after signing in, within the sign-out window around
     * the session's end time (see signOutWindow: earlier or later needs a
     * reason). A coordinator signing someone else out skips it.
     * The staff member's day rate is kept with the completed visit.
     *
     * @throws ValidationException
     */
    public function signOut(StaffDutySchedule $duty, array $data, bool $enforceWindow = true): void
    {
        if ($duty->live_in) {
            $this->signOutDay($duty, $data, $enforceWindow);

            return;
        }
        if (! $duty->sign_in) {
            $this->refuse('Sign in to this duty first.');
        }
        if ($duty->sign_out) {
            $this->refuse('You have already signed out of this duty.');
        }

        $now = CarbonImmutable::now($this->tenants->timezone());
        $early = $enforceWindow ? $this->signOutWindow($this->interval($duty)[1], $now, $data, 'session') : null;

        $duty->update([
            ...$this->earlySignOutFields($early),
            'sign_out' => true,
            'signout_time' => $now->format('H:i'),
            'signout_date' => $now->format('Y-m-d'),
            'signout_latitude' => $data['signout_latitude'] ?? null,
            'signout_longitude' => $data['signout_longitude'] ?? null,
            'daily_salary' => $this->dayRate($duty->staff_id),
        ]);

        if ($early) {
            $this->notifyEarlySignOut($duty, $early);
        }
    }

    /**
     * Start a day of a 24-hour duty: today (a coordinator may give another
     * day), on a day the duty runs and was not skipped, after signing out
     * of the previous day. With a `day_start_time`, from a few minutes
     * before it; later than the window needs a reason, as for a shift (12
     * hours late or more is half pay). Older duties without one have no window.
     *
     * @throws ValidationException
     */
    private function signInDay(StaffDutySchedule $duty, array $data, bool $enforceWindow): void
    {
        $now = CarbonImmutable::now($this->tenants->timezone());
        $early = config('homecare.attendance.signin_early_minutes');
        $late = config('homecare.attendance.signin_late_minutes');
        $timed = $enforceWindow && filled($duty->day_start_time);
        $windowDay = $timed ? $duty->signInDayAt($now, $early, $late) : null;
        $date = $windowDay ?? (! $enforceWindow && ! empty($data['date']) ? $data['date'] : $now->format('Y-m-d'));
        $lateIn = null;

        // Past the window: a late sign-in for the day that started last
        // (today's start time, or yesterday's if today's is still ahead),
        // with a reason. If that day is off or already worked, it is just early.
        if ($timed && $windowDay === null) {
            $todayStart = TimeFormat::at($now->format('Y-m-d'), $duty->day_start_time, $now->getTimezone()->getName());
            $dayStart = $now->gte($todayStart) ? $todayStart : $todayStart->subDay();
            $date = $dayStart->format('Y-m-d');

            $worked = DutyDay::where('duty_id', (string) $duty->getKey())->where('date', $date)->where('sign_in', true)->exists();
            if (! $duty->not_attended && (! $duty->covers($date) || $duty->isSkipped($date) || $worked)) {
                $from = ($now->lt($todayStart) ? $todayStart : $todayStart->addDay())->subMinutes($early);
                $this->refuse("You can sign in from {$from->format('g:i a')} on {$from->format('j M')}.");
            }
        }

        if ($duty->not_attended) {
            $this->refuse('This duty was cancelled.');
        }
        if (! $duty->covers($date) || $duty->isSkipped($date)) {
            $this->refuse('This duty does not run on '.CarbonImmutable::parse($date)->format('j M').'.');
        }

        $open = $this->openDay($duty);
        if ($open && $open->date !== $date) {
            $this->refuse('Sign out of '.CarbonImmutable::parse($open->date)->format('j M').' first.');
        }
        if (DutyDay::where('duty_id', (string) $duty->getKey())->where('date', $date)->where('sign_in', true)->exists()) {
            $this->refuse('You have already signed in for this day.');
        }
        if ($timed && $windowDay === null) {
            $start = TimeFormat::at($date, $duty->day_start_time, $now->getTimezone()->getName());
            $lateIn = $this->lateSignIn($start, $start->addDay(), $now, $data, '24-hour day');
        }
        if ($busy = $this->busyWith($duty)) {
            $this->refuse($busy);
        }

        DutyDay::updateOrCreate(
            ['duty_id' => (string) $duty->getKey(), 'date' => $date],
            [
                ...$this->lateSignInFields($lateIn),
                'patient_id' => $duty->patient_id,
                'staff_id' => $duty->staff_id,
                'sign_in' => true,
                'signin_time' => $now->format('H:i'),
                'signin_latitude' => $data['signin_latitude'] ?? null,
                'signin_longitude' => $data['signin_longitude'] ?? null,
                'sign_out' => false,
                'signout_time' => '',
            ],
        );

        if ($lateIn) {
            $this->notifyLateSignIn($duty, $lateIn);
        }
    }

    /**
     * End the open day of a 24-hour duty: within the sign-out window around
     * the day's start time the next day (handover; see signOutWindow).
     * Without a `day_start_time`, at any time. The day stays the one
     * signed in on.
     *
     * @throws ValidationException
     */
    private function signOutDay(StaffDutySchedule $duty, array $data, bool $enforceWindow): void
    {
        $day = $this->openDay($duty) ?? $this->refuse('Sign in for the day first.');
        $now = CarbonImmutable::now($this->tenants->timezone());

        $early = $enforceWindow && filled($duty->day_start_time)
            ? $this->signOutWindow($duty->dayEndsAt($day->date, $now->getTimezone()->getName()), $now, $data, '24 hours')
            : null;

        $day->update([
            ...$this->earlySignOutFields($early),
            'sign_out' => true,
            'signout_time' => $now->format('H:i'),
            'signout_date' => $now->format('Y-m-d'),
            'signout_latitude' => $data['signout_latitude'] ?? null,
            'signout_longitude' => $data['signout_longitude'] ?? null,
            'daily_salary' => $this->dayRate($duty->staff_id),
        ]);

        if ($early) {
            $this->notifyEarlySignOut($duty, $early);
        }
    }

    /**
     * Check a staff member's own sign-out against the window around $end:
     * open from `signout_early_minutes` before to `signout_late_minutes`
     * after. Outside it a reason is required (`early_reason` before,
     * `late_reason` after; `reason` works for either). The reason is
     * returned, with which side and when, to record and send to the admins.
     * Late sign-outs are never refused, so the day can still be paid.
     *
     * @return array{kind: 'early'|'late', reason: string, end: CarbonImmutable, at: CarbonImmutable}|null
     *
     * @throws ValidationException
     */
    private function signOutWindow(CarbonImmutable $end, CarbonImmutable $now, array $data, string $what): ?array
    {
        $from = $end->subMinutes(config('homecare.attendance.signout_early_minutes'));
        $until = $end->addMinutes(config('homecare.attendance.signout_late_minutes'));

        if ($now->gte($from) && $now->lte($until)) {
            return null;
        }

        $kind = $now->lt($from) ? 'early' : 'late';
        $reason = trim((string) ($data["{$kind}_reason"] ?? $data['reason'] ?? ''));
        if ($reason === '') {
            $this->refuse($kind === 'early'
                ? "The {$what} ends at {$end->format('g:i a')}. To sign out before {$from->format('g:i a')}, give a reason for leaving early."
                : "The {$what} ended at {$end->format('g:i a')} on {$end->format('j M')}. To sign out after {$until->format('g:i a')}, give a reason for signing out late.");
        }

        return ['kind' => $kind, 'reason' => $reason, 'end' => $end, 'at' => $now];
    }

    /** What an early or late sign-out records on the duty (or day); clears it otherwise. */
    private function earlySignOutFields(?array $outside): array
    {
        $early = ($outside['kind'] ?? null) === 'early';
        $late = ($outside['kind'] ?? null) === 'late';

        return [
            'early_signout' => $early,
            'early_signout_reason' => $early ? $outside['reason'] : null,
            'late_signout' => $late,
            'late_signout_reason' => $late ? $outside['reason'] : null,
        ];
    }

    /** Push to the center's admins (and owner) that someone signed out early or late, and why. */
    private function notifyEarlySignOut(StaffDutySchedule $duty, array $outside): void
    {
        $staff = $this->users->find($duty->staff_id);
        $who = $staff?->name ?: $duty->staff_id;
        $patient = $this->patients->find($duty->patient_id)?->patient_name ?? $duty->patient_id;
        $minutes = (int) round($outside['at']->diffInMinutes($outside['end'], true));
        $late = $outside['kind'] === 'late';
        $gap = $minutes >= 120 ? round($minutes / 60, 1).' hr' : "{$minutes} min";
        $when = $late ? "{$gap} after the end" : "{$gap} before the end";

        $this->notifyAdmins(
            $late ? 'Late sign-out' : 'Early sign-out',
            "{$who} signed out from {$patient} at {$outside['at']->format('g:i a, j M')}, {$when} ({$outside['end']->format('g:i a, j M')}). Reason: {$outside['reason']}",
            ['type' => $late ? 'late_signout' : 'early_signout', 'duty_id' => (string) $duty->getKey()],
        );
    }

    /** The day of a 24-hour duty signed in to and not yet signed out of. */
    private function openDay(StaffDutySchedule $duty): ?DutyDay
    {
        return DutyDay::where('duty_id', (string) $duty->getKey())
            ->where('sign_in', true)
            ->where('sign_out', '!=', true)
            ->orderBy('date', 'desc')
            ->first();
    }

    /** The staff member's current pay for a day's work, or null when not set. */
    private function dayRate(string $staffId): ?float
    {
        $rate = $this->users->find($staffId)?->daily_salary;

        return is_numeric($rate) ? (float) $rate : null;
    }

    /**
     * Show each 24-hour duty's sign in and out for a date the way a shift
     * carries them, so the apps show the same buttons. A day still open
     * from earlier (not signed out yet) is shown instead of an empty one.
     */
    public function withDayAttendance(Collection $duties, string $date): Collection
    {
        $ids = $duties->filter(fn (StaffDutySchedule $d) => $d->live_in)->map(fn ($d) => (string) $d->getKey())->values();
        if ($ids->isEmpty()) {
            return $duties;
        }

        $days = DutyDay::whereIn('duty_id', $ids->all())
            ->where(fn ($q) => $q->where('date', $date)->orWhere(fn ($q) => $q->where('sign_in', true)->where('sign_out', '!=', true)))
            ->get()
            ->groupBy('duty_id');

        return $duties->each(function (StaffDutySchedule $duty) use ($days, $date) {
            if (! $duty->live_in) {
                return;
            }
            $records = $days->get((string) $duty->getKey(), collect());
            $day = $records->firstWhere('date', $date)
                ?? $records->first(fn (DutyDay $d) => $d->sign_in && ! $d->sign_out && $d->date < $date);

            $duty->attendance_date = $day?->date ?? $date;
            $duty->sign_in = (bool) $day?->sign_in;
            $duty->signin_time = $day?->signin_time ?? '';
            $duty->sign_out = (bool) $day?->sign_out;
            $duty->signout_time = $day?->signout_time ?? '';
            $duty->early_signout = (bool) $day?->early_signout;
            $duty->early_signout_reason = $day?->early_signout_reason;
            $duty->late_signout = (bool) $day?->late_signout;
            $duty->late_signout_reason = $day?->late_signout_reason;
            $duty->signout_date = $day?->signout_date;
            $duty->late_signin = (bool) $day?->late_signin;
            $duty->late_signin_reason = $day?->late_signin_reason;
            $duty->late_signin_minutes = $day?->late_signin_minutes;
            $duty->half_pay = (bool) $day?->half_pay;
        });
    }

    /**
     * A photo of the staff member with the patient, taken at the patient's
     * home as proof of the visit: during a signed-in visit, or on any day
     * of a 24-hour duty. Kept on the duty with the time and GPS position.
     *
     * @return array{url: string, date: string, time: string, latitude: ?float, longitude: ?float, staff_id: string}
     *
     * @throws ValidationException
     */
    public function addPresencePhoto(StaffDutySchedule $duty, UploadedFile $photo, array $data): array
    {
        $now = CarbonImmutable::now($this->tenants->timezone());
        $today = $now->format('Y-m-d');

        if ($duty->not_attended) {
            $this->refuse('This duty was marked as not attended.');
        }
        if ($duty->live_in) {
            if (! $duty->covers($today) || $duty->isSkipped($today)) {
                $this->refuse('You can add a photo only on a day you are on this duty.');
            }
        } elseif (! $duty->sign_in || $duty->sign_out) {
            $this->refuse('Sign in to the duty first. Photos can be added until you sign out.');
        }

        $entry = [
            'url' => $this->files->storeUpload($photo, "patients/{$duty->patient_id}/presence"),
            'date' => $today,
            'time' => $now->format('H:i'),
            'latitude' => isset($data['latitude']) ? (float) $data['latitude'] : null,
            'longitude' => isset($data['longitude']) ? (float) $data['longitude'] : null,
            'staff_id' => $duty->staff_id,
        ];

        StaffDutySchedule::where('_id', $duty->getKey())->push('presence_photos', [$entry]);

        return $entry;
    }

    /**
     * Why the staff member cannot start this duty now: still signed in to
     * another visit that is still running, or on a 24-hour duty with
     * another patient today. A visit whose time is over but was never
     * signed out (forgotten) does not block: it stays without a sign-out
     * for the coordinator to see, and can still be signed out from its day.
     */
    private function busyWith(StaffDutySchedule $duty): ?string
    {
        $timezone = $this->tenants->timezone();
        $now = CarbonImmutable::now($timezone);
        $today = $now->format('Y-m-d');

        $open = StaffDutySchedule::where('staff_id', $duty->staff_id)
            ->where('_id', '!=', $duty->getKey())
            ->where('sign_in', true)
            ->where('sign_out', '!=', true)
            ->where('not_attended', '!=', true)
            ->get()
            ->first(fn (StaffDutySchedule $d) => ! $d->live_in && $now->lt($this->interval($d)[1]));
        if ($open) {
            $name = $this->patients->find($open->patient_id)?->patient_name ?? $open->patient_id;
            $end = $this->interval($open)[1];

            return "You are still signed in to your duty with {$name} until {$end->format('g:i a')}. Sign out of it first.";
        }

        $openDay = DutyDay::where('staff_id', $duty->staff_id)
            ->where('duty_id', '!=', (string) $duty->getKey())
            ->where('sign_in', true)
            ->where('sign_out', '!=', true)
            ->get()
            ->first(function (DutyDay $day) use ($now, $timezone) {
                $stay = StaffDutySchedule::find($day->duty_id);
                $end = $stay && filled($stay->day_start_time)
                    ? $stay->dayEndsAt($day->date, $timezone)
                    : CarbonImmutable::parse($day->date, $timezone)->addDay()->endOfDay();

                return $now->lt($end);
            });
        if ($openDay) {
            $name = $this->patients->find($openDay->patient_id)?->patient_name ?? $openDay->patient_id;

            return "You are still signed in to your 24-hour duty with {$name}. Sign out of it first.";
        }

        $stay = $this->liveInOn($today)
            ->where('staff_id', $duty->staff_id)
            ->where('_id', '!=', $duty->getKey())
            ->get()
            ->first(fn (StaffDutySchedule $d) => ! $d->isSkipped($today));
        if ($stay) {
            $name = $this->patients->find($stay->patient_id)?->patient_name ?? $stay->patient_id;

            return "You are on 24-hour duty with {$name} until {$stay->end_date}. Ask your coordinator to reschedule before attending another patient.";
        }

        return null;
    }

    /** When the duty starts and ends, in the center's timezone (ending "before" it starts means overnight). */
    private function interval(StaffDutySchedule $duty): array
    {
        $timezone = $this->tenants->timezone();
        $start = TimeFormat::at($duty->date, $duty->start_time, $timezone);
        $end = TimeFormat::at($duty->end_date ?: $duty->date, $duty->end_time, $timezone);

        return [$start, $end <= $start ? $end->addDay() : $end];
    }

    /** @throws ValidationException */
    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['duty' => $message]);
    }

    public function markNotAttended(StaffDutySchedule $duty, ?string $reason): void
    {
        $duty->update(['not_attended' => true, 'not_attended_reason' => (string) $reason]);
    }

    /**
     * A staff member's work on a date, with patient name and address:
     * visits ending that day, plus 24-hour duties running through it
     * (shown every day until their end date, except days they skip).
     */
    public function forStaffOn(string $staffId, string $date): Collection
    {
        $visits = StaffDutySchedule::where('staff_id', $staffId)
            ->where('end_date', $date)
            ->where('not_attended', false)
            ->where('live_in', '!=', true)
            ->get();

        // Today also lists visits from earlier days never signed out of, so
        // they can still be signed out (late, with a reason) and paid.
        if ($date === $this->today()) {
            $visits = $visits->concat(StaffDutySchedule::where('staff_id', $staffId)
                ->where('end_date', '<', $date)
                ->where('end_date', '>=', CarbonImmutable::parse($date)->subDays(7)->format('Y-m-d'))
                ->where('sign_in', true)
                ->where('sign_out', '!=', true)
                ->where('not_attended', false)
                ->where('live_in', '!=', true)
                ->get());
        }

        $liveIn = $this->liveInOn($date)
            ->where('staff_id', $staffId)
            ->get()
            ->reject(fn (StaffDutySchedule $duty) => $duty->isSkipped($date));

        $duties = $liveIn->concat($visits)->sortBy('start_time')->values();

        return $this->withPatients($this->withDayAttendance($duties, $date), withAddress: true);
    }

    /** Every duty starting on a date, with staff and patient names (for booking drivers). */
    public function startingOn(string $date): Collection
    {
        $duties = StaffDutySchedule::where('date', $date)->orderBy('start_time')->get();

        return $this->withStaff($this->withPatients($duties, withAddress: true), 'staff_name');
    }

    /** The duty board for a day: duties starting then, plus 24-hour duties already running. */
    public function onDay(string $date): Collection
    {
        $running = $this->liveInOn($date)->where('date', '<', $date)->get();
        $duties = $running->concat(StaffDutySchedule::where('date', $date)->orderBy('start_time')->get());

        return $this->decorate($this->withDayAttendance($duties, $date));
    }

    /** Live-in duties running on a date (not cancelled). */
    public function liveInOn(string $date)
    {
        return StaffDutySchedule::where('live_in', true)
            ->where('date', '<=', $date)
            ->where('end_date', '>=', $date)
            ->where('not_attended', false);
    }

    /** Duties starting on or after a date, newest first, with staff (`name`) and patient names. */
    public function since(string $date): Collection
    {
        $duties = StaffDutySchedule::where('date', '>=', $date)->orderBy('date', 'desc')->get();

        return $this->withStaff($this->withPatients($duties), 'name');
    }

    /** A patient's duties, newest first, with the staff member's name. */
    public function forPatient(string $patientId): Collection
    {
        $duties = StaffDutySchedule::where('patient_id', $patientId)->orderBy('date', 'desc')->get();

        return $this->withStaff($duties, 'staff_name');
    }

    /** Attended (or upcoming) sessions of a patient with one role. */
    public function sessions(string $patientId, ?string $role): Collection
    {
        return StaffDutySchedule::where('patient_id', $patientId)
            ->when($role, fn ($q) => $q->where('role', $role))
            ->where('not_attended', false)
            ->orderBy('date')
            ->get();
    }

    /** Every duty of a staff member, newest first, with patient names. */
    public function history(string $staffId): Collection
    {
        $duties = StaffDutySchedule::where('staff_id', $staffId)->orderBy('date', 'desc')->get();

        return $this->withPatients($duties);
    }

    /** @return array{staff_name: ?string, patient_name: ?string, attendance_data: Collection} */
    public function attendance(string $staffId, string $patientId): array
    {
        return [
            'staff_name' => $this->users->find($staffId)?->displayName(),
            'patient_name' => $this->patients->find($patientId)?->patient_name,
            'attendance_data' => StaffDutySchedule::where('staff_id', $staffId)
                ->where('patient_id', $patientId)
                ->orderBy('date', 'desc')
                ->get(),
        ];
    }

    /** The duty matching an exact slot (how the legacy app found a duty it listed). */
    public function findSlot(array $slot): ?StaffDutySchedule
    {
        $fields = ['patient_id', 'staff_id', 'date', 'start_time', 'end_date', 'end_time'];

        return StaffDutySchedule::where(array_intersect_key($slot, array_flip($fields)))->first();
    }

    /** Add patient name and address, and staff name, to duties. */
    public function decorate(Collection $duties): Collection
    {
        return $this->withStaff($this->withPatients($duties, withAddress: true), 'staff_name');
    }

    /**
     * 24-hour (live-in) duties get whole-day times; shifts keep the times
     * sent. `live_in` decides; without it a duty keeps what it was, and a
     * new caretaker duty without times (older apps) is live-in.
     */
    private function withLiveIn(array $data, ?StaffDutySchedule $existing = null): array
    {
        $liveIn = match (true) {
            array_key_exists('live_in', $data) && $data['live_in'] !== null => filter_var($data['live_in'], FILTER_VALIDATE_BOOLEAN),
            $existing !== null => (bool) $existing->live_in,
            default => StaffDutySchedule::isLiveInRole($data['role'] ?? null) && empty($data['start_time']),
        };

        return $liveIn
            ? [...$data, ...StaffDutySchedule::liveInFields()]
            : [...$data, 'live_in' => false, 'day_start_time' => null];
    }

    /** Service and fees left blank on the duty come from the patient's registration. */
    private function withServiceOf(array $data, Patient $patient): array
    {
        return [
            ...$data,
            'service' => ($data['service'] ?? null) ?: ($patient->service ?: null),
            'fees' => ($data['fees'] ?? null) ?? ($patient->fees ?? null),
        ];
    }

    /**
     * The duty WhatsApp to the patient. When the staff member has both a
     * profile photo and an Aadhaar card, and a "<template>_with_profile"
     * template (same text plus a document header "<documents url>/{{n}}")
     * is configured, that one goes instead, with their staff profile PDF
     * attached: its path is the last variable.
     */
    private function sendToPatient(Patient $patient, ?User $staff, string $template, array $variables): void
    {
        $withProfile = "{$template}_with_profile";
        $profile = config("homecare.twilio.templates.{$withProfile}") ? $this->profilePdf->forWhatsApp($staff) : null;

        $profile
            ? $this->whatsapp->send($patient->mobile, $withProfile, [...$variables, $profile])
            : $this->whatsapp->send($patient->mobile, $template, $variables);
    }

    /**
     * Tell the staff member, patient and driver about a new or moved duty.
     * The staff member also gets the service and fees when the patient has
     * a service; the patient's phone number is not sent to them.
     */
    private function notifyAssignment(StaffDutySchedule $duty, Patient $patient, ?User $driver, bool $rescheduled): void
    {
        $staff = $this->users->find($duty->staff_id);
        $staffName = $staff?->displayName();
        $patientMobile = $patient->mobile ?: 'not provided';
        // Live-in duties have no visit time: the templates' time slot says how long the stay is.
        $time = $duty->live_in ? "24-hour care until {$duty->end_date}" : TimeFormat::to12Hour($duty->start_time);
        $homecare = $this->tenants->displayName();
        $directions = $this->patients->directionsLink($patient);

        // The nurse or caretaker is not sent the patient's phone number.
        $toStaff = [$staffName, $patient->patient_name, $duty->date, $time, $patient->address ?: 'not provided', $directions ?: 'not available'];
        $toPatient = [$patient->patient_name, $staffName, $homecare, $duty->date, $time];

        // Only the nurse or caretaker is told the service and fees (when the
        // patient has a service); the patient gets the same message either
        // way, with the staff profile PDF and police verification when there are.
        $service = trim((string) ($duty->service ?: $patient->service ?: $patient->service_package));
        if ($service !== '' && config('homecare.twilio.templates.staff_duty_private_with_service')) {
            $fees = filled($patient->fees) ? trim($patient->fees.' '.config('homecare.twilio.currency')) : 'not set';
            $this->whatsapp->send($this->reference->userNumber($staff), 'staff_duty_private_with_service', [...$toStaff, $service, $fees]);
        } else {
            $this->whatsapp->send($this->reference->userNumber($staff), 'staff_duty_private', $toStaff);
        }
        $this->sendToPatient($patient, $staff, $rescheduled ? 'patient_duty_rescheduled' : 'patient_duty', $toPatient);
        if ($police = $this->profilePdf->policeVerificationForWhatsApp($staff)) {
            $this->whatsapp->send($patient->mobile, 'patient_police_verification', [$staffName, $police]);
        }

        if ($driver) {
            $this->whatsapp->send($this->reference->userNumber($driver), $rescheduled ? 'driver_duty_rescheduled' : 'driver_duty', [
                $driver->name, $staffName, $duty->date, $time, $patient->address, $directions, $patientMobile,
            ]);
        }

        $type = $rescheduled ? 'duty_rescheduled' : 'duty_assigned';
        $when = match (true) {
            ! $duty->live_in => "on {$duty->date} at {$time}",
            $duty->date === $duty->end_date => "on {$duty->date} (24-hour care)",
            default => "from {$duty->date} to {$duty->end_date} (24-hour care)",
        };
        $data = ['type' => $type, 'dutyId' => (string) $duty->getKey(), 'date' => $duty->date];

        $this->push->notify(
            $staff,
            $rescheduled ? 'Duty rescheduled' : 'New duty',
            "{$patient->patient_name} {$when}.",
            $data,
        );

        if ($driver) {
            $this->push->notify(
                $driver,
                $rescheduled ? 'Trip rescheduled' : 'New trip',
                "Drive {$staffName} to {$patient->patient_name} {$when}.",
                [...$data, 'type' => $rescheduled ? 'trip_rescheduled' : 'trip_assigned'],
            );
        }
    }

    /** One push for a whole series, not one per duty. */
    private function pushSeries(Collection $duties): void
    {
        $first = $duties->first();
        if (! $first) {
            return;
        }

        $patient = $this->patients->find($first->patient_id);
        $count = $duties->count();
        $range = $count > 1 ? "from {$first->date} to {$duties->last()->date}" : "on {$first->date}";

        $this->push->notify(
            $this->users->find($first->staff_id),
            $count > 1 ? "{$count} new duties" : 'New duty',
            trim(($patient?->patient_name ?? '').' '.$range.' at '.TimeFormat::to12Hour($first->start_time)).'.',
            ['type' => 'duty_assigned', 'date' => $first->date],
        );
    }

    private function packageOf(Patient $patient): array
    {
        if (! $patient->service_package) {
            return [];
        }

        return [
            'service_package' => $patient->service_package,
            'fees' => $patient->fees,
            'services' => [['service_package' => $patient->service_package, 'fees' => $patient->fees]],
        ];
    }

    private function withPatients(Collection $duties, bool $withAddress = false): Collection
    {
        $patients = $this->patients->byUsername($duties->pluck('patient_id'), ['username', 'patient_name', 'address']);

        return $duties->each(function (StaffDutySchedule $duty) use ($patients, $withAddress) {
            $duty->patient_name = $patients->get($duty->patient_id)?->patient_name;
            if ($withAddress) {
                $duty->address = $patients->get($duty->patient_id)?->address;
            }
        });
    }

    private function withStaff(Collection $duties, string $as): Collection
    {
        $staff = $this->users->byUsername($duties->pluck('staff_id'));

        return $duties->each(fn (StaffDutySchedule $duty) => $duty->{$as} = $staff->get($duty->staff_id)?->displayName());
    }
}
