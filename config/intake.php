<?php

return [
    /*
    | The daily job that emails practices whose intake reminder is due. Off until the team is ready
    | for real emails to go out on their own; the Remind buttons on Intake Reminders always work.
    */
    'reminders_enabled' => (bool) env('INTAKE_REMINDERS_ENABLED', false),
];
