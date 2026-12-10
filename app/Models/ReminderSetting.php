<?php

namespace App\Models;

use App\Enums\ReminderCategory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** The intake reminder schedule and email draft for one category (set on Intake Reminders). */
#[Fillable(['category', 'enabled', 'window_days', 'every_days', 'after_every_days', 'subject', 'body'])]
class ReminderSetting extends Model
{
    /** Allowed ranges, in days (guide section 4.3). */
    public const WINDOW_RANGE = [7, 365];

    public const EVERY_RANGE = [1, 90];

    /** 0 stops the reminders after the first period. */
    public const AFTER_EVERY_RANGE = [0, 180];

    protected function casts(): array
    {
        return [
            'category' => ReminderCategory::class,
            'enabled' => 'boolean',
        ];
    }

    /** The drafts the system started with, for "Use the original draft". */
    public const DEFAULTS = [
        'draft' => [
            'subject' => 'Finish your practice intake for {Practice name}',
            'body' => "Hi {Recipient name},\n\nThe practice intake for {Practice name} was started but has not been submitted yet. It stopped at the {Current screen} screen, and it has been open for {Days open} days.\n\nYour answers so far are saved. Finishing the intake lets us set up your compliance program.\n\n{Intake link}\n\nIf you have questions, reply to this email and our team will help.\n\nThe Empower Marketplace team",
        ],
        'reo' => [
            'subject' => 'Action needed: corrections to the practice intake for {Practice name}',
            'body' => "Hi {Recipient name},\n\nWe reviewed the practice intake for {Practice name} and sent it back for a few corrections {Days open} days ago. It has not been resubmitted yet.\n\nOpen the intake to see what needs to change, then submit it again.\n\n{Intake link}\n\nIf you have questions, reply to this email and our team will help.\n\nThe Empower Marketplace team",
        ],
    ];

    public static function for(ReminderCategory $category): self
    {
        return self::where('category', $category->value)->firstOrFail();
    }
}
