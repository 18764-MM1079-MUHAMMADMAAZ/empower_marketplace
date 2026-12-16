<?php

/*
 * App-wide wording for the most common validation errors, so every form says the same thing.
 * Only the keys listed here override Laravel's defaults; the rest still come from the framework.
 * :Attribute is the field's display name (see each form's attribute names), capitalised.
 */
return [
    'required' => ':Attribute is required.',
    'required_if' => ':Attribute is required.',
    'required_without' => ':Attribute is required.',
    'email' => 'Please enter a valid email address.',
    'min' => [
        'string' => ':Attribute must be at least :min characters.',
    ],
    'max' => [
        'string' => ':Attribute must be no more than :max characters.',
    ],
    'between' => [
        'string' => ':Attribute must be between :min and :max characters.',
    ],
];
