<?php

return [
    /*
    | The daily job that emails practices whose intake reminder is due. Off until the team is ready
    | for real emails to go out on their own; the Remind buttons on Intake Reminders always work.
    */
    'reminders_enabled' => (bool) env('INTAKE_REMINDERS_ENABLED', false),

    /*
    | Whether a user (or order) that holds compliance records (a paid plan, a submitted intake or
    | generated documents) is protected from deletion. Off while the team is testing, so deleting a user
    | removes everything they own. Set PROTECT_COMPLIANCE_RECORDS=true when the site goes live: those
    | users can then only be deactivated.
    */
    'protect_compliance_records' => (bool) env('PROTECT_COMPLIANCE_RECORDS', false),
];
