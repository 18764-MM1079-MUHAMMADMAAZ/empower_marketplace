<x-mail::message :message="$message ?? null">
@if($stage === \App\Enums\SignupReminderStage::Checkout)
# You're almost there, {{ $firstName }}

You started setting up your Empower compliance account but haven't chosen a package yet.

Each package sets your practice up with the compliance documents, tools and support it needs,
tailored to your practice. It only takes a few minutes to finish.

<x-mail::button :url="$continueUrl">
Choose My Package
</x-mail::button>
@else
# Let's finish your practice intake, {{ $firstName }}

Thanks for purchasing {{ $packageName ? '**'.$packageName.'**' : 'your compliance package' }}.
We can't start building your compliance manuals until you've told us about your practice and
submitted your intake.

Your answers are saved as you go, so you'll pick up right where you left off.

<x-mail::button :url="$continueUrl">
Continue My Intake
</x-mail::button>
@endif

@if($isFinal)
This is the last reminder we'll send about this.
@endif

Thanks,<br>
{{ config('app.name') }}

<x-slot:subcopy>
Don't want these reminders? [Unsubscribe]({{ $unsubscribeUrl }}). You'll still get emails about your orders and documents.
</x-slot:subcopy>
</x-mail::message>
