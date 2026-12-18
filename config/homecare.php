<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Tenancy
    |--------------------------------------------------------------------------
    |
    | Each homecare center gets its own MongoDB database named
    | "<prefix><homecare_id>". Atlas limits database names to 38 bytes, so
    | longer names are shortened with a stable hash suffix (TenantService).
    |
    */

    'tenant' => [
        'database_prefix' => env('TENANT_DB_PREFIX', 'homecare_'),
        'max_database_name_length' => 38,
    ],

    /*
    |--------------------------------------------------------------------------
    | Legacy mobile API
    |--------------------------------------------------------------------------
    |
    | The old mobile app calls the unversioned /api/* routes and was issued
    | tokens that never expired. Tokens issued through the legacy login
    | endpoints get this lifetime (minutes) instead of the default JWT_TTL.
    |
    */

    'legacy' => [
        'token_ttl' => (int) env('JWT_LEGACY_TTL', 43200), // 30 days
    ],

    /*
    |--------------------------------------------------------------------------
    | Twilio WhatsApp
    |--------------------------------------------------------------------------
    |
    | Template (content) SIDs are the approved WhatsApp templates the old app
    | used. They are not secrets, but keep them overridable per environment.
    |
    */

    'twilio' => [
        // Appended to fees in messages ("250 AED").
        'currency' => env('HOMECARE_CURRENCY', 'Rs'),
        'sid' => env('TWILIO_AUTH_SID'),
        'token' => env('TWILIO_AUTH_TOKEN'),
        'whatsapp_from' => env('TWILIO_WHATSAPP_FROM'),
        'templates' => [
            'patient_registered' => env('TWILIO_TPL_PATIENT_REGISTERED', 'HX0042acbf8a6ac95bf82bfe337cc1aa10'),
            'staff_duty_with_package' => env('TWILIO_TPL_STAFF_DUTY_WITH_PACKAGE', 'HX6f9897d8aacccd963ce7318dc85a22f4'),
            'staff_duty_with_package_no_driver' => env('TWILIO_TPL_STAFF_DUTY_WITH_PACKAGE_NO_DRIVER', 'HXd66ab367652cfda8e7890afee28a84c0'),
            'patient_duty_with_package' => env('TWILIO_TPL_PATIENT_DUTY_WITH_PACKAGE', 'HX40072c58813176c6d64b7cbc42711d60'),
            'staff_duty' => env('TWILIO_TPL_STAFF_DUTY', 'HXeadddbab85790b02c8f571b357575147'),
            'staff_duty_no_driver'  => env('TWILIO_TPL_STAFF_DUTY_NO_DRIVER', 'HX51ae52dcf3ce5f2a2be024daf5e26c30'),
            'patient_duty' => env('TWILIO_TPL_PATIENT_DUTY', 'HX30980aa123e2785aa21c6e1f7572e444'),
            'patient_duty_rescheduled' => env('TWILIO_TPL_PATIENT_DUTY_RESCHEDULED', 'HX5fcd73ce4d1374210f6648a105e3740a'),
            'driver_duty' => env('TWILIO_TPL_DRIVER_DUTY', 'HX1d1f68f5c2e6cd111315a9cc917ddc33'),
            'driver_duty_rescheduled' => env('TWILIO_TPL_DRIVER_DUTY_RESCHEDULED', 'HX84d91dc968afd6604e8399dc85205f26'),

            // The two patient templates above plus the staff profile PDF (photo,
            // Aadhaar, name, experience) as a document header
            // "https://hccsdoc.osteos.io/{{6}}". Sent instead of the plain one when
            // the staff member has a profile photo and an Aadhaar card
            // (StaffProfilePdfService, DutyScheduleService::sendToPatient).
            // {{1}} patient, {{2}} staff, {{3}} homecare, {{4}} date, {{5}} time, {{6}} PDF path.
            'patient_duty_with_profile' => env('TWILIO_TPL_PATIENT_DUTY_WITH_PROFILE', 'HX1128a80d8dd888df508fad439552ce9e'),
            'patient_duty_rescheduled_with_profile' => env('TWILIO_TPL_PATIENT_DUTY_RESCHEDULED_WITH_PROFILE', 'HXab5506ccfa302621cb25b0d0670bf804'),

            // Sent to the patient after the duty message when the staff member
            // has a police verification uploaded, as a document header
            // "https://hccsdoc.osteos.io/{{2}}". {{1}} staff, {{2}} file path.
            'patient_police_verification' => env('TWILIO_TPL_PATIENT_POLICE_VERIFICATION', 'HX7902f9d98e403bdd801526292082c256'),

            // The duty message to the nurse or caretaker, without the patient's
            // phone number or the driver (these replace staff_duty* above).
            // {{1}} staff, {{2}} patient, {{3}} date, {{4}} time, {{5}} address, {{6}} address link;
            // the "with service" one adds {{7}} service, {{8}} fees (sent when
            // the patient has a service).
            'staff_duty_private' => env('TWILIO_TPL_STAFF_DUTY_PRIVATE', 'HX19781dc4f31656bc9ae14684f3273932'),
            'staff_duty_private_with_service' => env('TWILIO_TPL_STAFF_DUTY_PRIVATE_WITH_SERVICE', 'HX299273a9a45ef9902e1057b76d466972'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Attendance
    |--------------------------------------------------------------------------
    |
    | Duty times are local to the homecare center. Sign-in is allowed from
    | `signin_early_minutes` before the start time to `signin_late_minutes`
    | after it. Sign-out is open from `signout_early_minutes` before the end
    | time to `signout_late_minutes` after it; signing out earlier needs a
    | reason (admins get a push), and after it closes only a coordinator
    | can sign the staff member out. The mobile app shows the same
    | limits (useDutyActions.js), so change both together. The center's
    | timezone comes from its country unless
    | HOMECARE_TIMEZONE is set (e.g. "Asia/Kolkata").
    |
    */

    'attendance' => [
        'timezone' => env('HOMECARE_TIMEZONE'),
        'signin_early_minutes' => (int) env('SIGNIN_EARLY_MINUTES', 30),
        'signin_late_minutes' => (int) env('SIGNIN_LATE_MINUTES', 30),
        'signout_early_minutes' => (int) env('SIGNOUT_EARLY_MINUTES', 30),
        'signout_late_minutes' => (int) env('SIGNOUT_LATE_MINUTES', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Patient documents
    |--------------------------------------------------------------------------
    |
    | Uploads (documents, IDs, specimen images, signatures, audio notes) go
    | to this disk under "<homecare_id>/...". Stored URLs are built from
    | `url`, which the legacy app served through a CDN in front of the
    | "homecarecenters" bucket.
    |
    */

    // Without an S3 bucket (local development) files go to the public disk,
    // served from APP_URL/storage (run `php artisan storage:link` once).
    'documents' => [
        'disk' => env('DOCUMENTS_DISK', env('AWS_BUCKET') ? 's3' : 'public'),
        'url' => env('DOCUMENTS_URL', env('AWS_BUCKET') ? 'https://hccsdoc.osteos.io' : rtrim((string) env('APP_URL', 'http://localhost'), '/').'/storage'),
        'max_upload_kb' => (int) env('DOCUMENTS_MAX_UPLOAD_KB', 20480),
    ],

];
