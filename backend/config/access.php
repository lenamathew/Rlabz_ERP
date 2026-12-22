<?php

/*
|--------------------------------------------------------------------------
| Deployment access restrictions
|--------------------------------------------------------------------------
|
| Optional switches for restricting who can use a deployed copy of the ERP
| (for example a demo deployment shown to a reviewer).
|
| Both settings default to "unrestricted", so a local or development setup
| that does not define them behaves exactly as before.
|
*/

return [

    /*
     | Comma-separated list of e-mail addresses that are allowed to log in.
     | Empty (the default) means every account may log in as usual.
     | Comparison is case-insensitive.
     */
    'allowed_login_emails' => array_values(array_filter(array_map(
        static fn ($email) => strtolower(trim($email)),
        explode(',', (string) env('DEMO_ALLOWED_LOGIN_EMAILS', ''))
    ))),

    /*
     | Whether POST /api/auth/register may create new accounts.
     | Defaults to true (current behaviour); set to false on a public deployment.
     */
    'public_registration' => filter_var(
        env('ALLOW_PUBLIC_REGISTRATION', true),
        FILTER_VALIDATE_BOOLEAN
    ),

];
