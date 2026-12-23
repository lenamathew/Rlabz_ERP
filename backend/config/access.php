<?php

/*
|--------------------------------------------------------------------------
| Deployment access restrictions
|--------------------------------------------------------------------------
|
| Optional switches for restricting who can use a deployed copy of the ERP
| (for example a demo deployment shown to a reviewer).
|
| Local and development setups (APP_ENV other than "production") that do not
| define these variables behave exactly as before: everyone may log in and
| register. A production deployment FAILS CLOSED: unless configured otherwise,
| only allowlisted e-mails may log in (none, if the list is empty) and public
| registration is off, so a forgotten variable can never open the site.
|
*/

// "Deployed" = APP_ENV=production, or running on Railway (Railway injects these
// variables into every service), so a forgotten APP_ENV cannot open the site either.
$isProduction = env('APP_ENV') === 'production'
    || (string) env('RAILWAY_ENVIRONMENT_NAME', '') !== ''
    || (string) env('RAILWAY_ENVIRONMENT', '') !== ''
    || (string) env('RAILWAY_PROJECT_ID', '') !== '';

return [

    /*
     | Comma-separated list of e-mail addresses that are allowed to log in.
     | Comparison is case-insensitive.
     */
    'allowed_login_emails' => array_values(array_filter(array_map(
        static fn ($email) => strtolower(trim($email)),
        explode(',', (string) env('DEMO_ALLOWED_LOGIN_EMAILS', ''))
    ))),

    /*
     | Whether logins are limited to allowed_login_emails.
     | Default: on in production (empty list = nobody may log in), off elsewhere.
     | A non-empty allowlist always restricts logins, whatever this setting says.
     */
    'restrict_logins' => filter_var(
        env('DEMO_RESTRICT_LOGINS', $isProduction),
        FILTER_VALIDATE_BOOLEAN
    ),

    /*
     | Whether POST /api/auth/register may create new accounts.
     | Default: off in production, on elsewhere (current local behaviour).
     */
    'public_registration' => filter_var(
        env('ALLOW_PUBLIC_REGISTRATION', !$isProduction),
        FILTER_VALIDATE_BOOLEAN
    ),

];
