// Guided tours for the admin panel, built on driver.js. driver.js (and its stylesheet) are
// imported on demand so the library is only downloaded when a tour actually starts.
//
// Each page's tour is a list of steps keyed by route name (see <body data-admin-page>); a step
// points at an element marked with data-tour="…" in the Blade views. Steps whose element isn't on
// screen (e.g. the sidebar on mobile, or a row that doesn't exist yet) are skipped.
const SEEN_KEY = 'empower-admin-tour-seen';

const step = (target, title, description, side = 'bottom') => ({
    element: `[data-tour="${target}"]`,
    popover: { title, description, side },
});

const sidebar = step('sidebar', 'Navigation', 'Everything you manage lives here. The sidebar stays in place on every page.', 'right');
const bell = step('bell', 'Notifications', 'New sign-ups, payments, intake submissions and client replies appear here. Click one to jump straight to it.');
const account = step('account', 'Your account', 'Manage your profile or log out. You can replay this tour on any page with the "Take a tour" button.');

const search = (what) => step('search', 'Search', `Type to find ${what}. Results update as you type.`);
const exportStep = (what) => step('export', 'Export to Excel', `Downloads ${what} as a spreadsheet, respecting the filters you've applied.`);
const table = (description) => step('table', 'The list', description, 'top');

export const TOURS = {
    'admin.dashboard': [
        sidebar,
        bell,
        step('stats', 'At a glance', 'Submissions waiting for review, total orders, stale documents and new leads. Each card opens its list.'),
        step('purchase-gating', 'Purchase gating', 'Pick a date and time and click "Save date" to hold back public purchases until then. talkEHR and CareCloud SSO clients can still buy; everyone else sees "Sign up for updates". "Open now" lifts the gate immediately.', 'top'),
        step('call-booking', 'Specialist call booking', 'Shows whether clients can book a call and how many requests are pending. "Edit settings" switches booking on or off and edits the topics; "View requests" opens the call list.', 'top'),
        step('ai-usage', 'OpenAI usage', 'Daily API calls over the last two weeks, so unexpected spikes in document processing are easy to spot.', 'top'),
        account,
    ],
    'admin.submissions': [
        sidebar,
        step('filter', 'Filter by status', 'Switch between Submitted, Under Review, Approved and Rejected. The number beside each tab is how many submissions are in it.'),
        search('a submission by practice name or email'),
        table('Each row is a client submission. Submissions move to Under Review as soon as the client submits; open one to review it and start document generation.'),
    ],
    'admin.submissions.show': [
        sidebar,
        step('send-back', 'Send back for resubmission', 'Returns the intake to the client so they can correct and resubmit it.', 'left'),
        step('overview', 'Practice overview', 'The practice, its contact email, package, status, specialty, billable providers and OSHA locations.'),
        step('uploads', 'Uploaded forms', 'Everything the client uploaded, with its AI review status. The AI reads these as soon as they arrive.', 'top'),
        step('lms', 'Empower LMS', 'Shows whether the client\'s training account was created in Moodle and which courses they\'re enrolled in. Use the button to provision or retry.', 'top'),
        step('team', 'Practice team & compliance contacts', 'The compliance hotline, committee and governing board or owners. Use the pencil to correct them before generating documents.', 'top'),
        step('answers', 'Practice intake answers', 'The client\'s answers to the intake questions, section by section. These drive the manuals\' content, so fix any answer here first.', 'top'),
        step('document-review', 'Document review', 'Every document the package includes and its status. Download, approve, regenerate or revoke each one, or upload a custom file. The Security Risk Assessment, Exclusions Screening and Coding & Documentation Mini Audit are uploaded manually.', 'top'),
        step('document-actions', 'Document actions', 'AI generation never starts on its own. Once you\'ve reviewed the answers and uploads, open a document\'s Actions menu and choose Approve for generation. The same menu has Regenerate, Revoke and Delete. When a document is ready, click Approve beside it to release it to the client.', 'left'),
        step('questions', 'Questions for the client', 'Ask the client a question and see every question and answer in one thread. Replies appear here automatically.', 'top'),
        step('decision', 'Review decision', 'Approve to release every ready document to the client at once, or reject with notes explaining what to fix.', 'top'),
    ],
    'admin.orders': [
        sidebar,
        step('date-range', 'Date range', 'Limit the list to orders placed between two dates.'),
        step('filter', 'Status filter', 'Show only orders in a particular status.'),
        search('an order by client name or email'),
        exportStep('the orders'),
        step('finance-report', 'Send Finance Report', 'Emails yesterday\'s new and cancelled orders to Finance right now, the same report that goes out automatically each morning.'),
        table('Each row is an order. Mark an order as processed in the Finance column once Finance has handled it.'),
        step('row-actions', 'Order actions', '"Order form" opens the order\'s PDF order form, "Resend to Finance" emails that form to Finance straight away, and the pencil edits the order.', 'left'),
    ],
    'admin.leads': [
        sidebar,
        search('a lead by name, email or practice'),
        step('filter', 'Source filter', 'Tell contact-form enquiries apart from people who signed up for updates, and leads you added by hand.'),
        exportStep('the leads'),
        step('new', 'Add a lead', 'Create a lead manually, for example from a phone call or a referral.'),
        table('Each row shows who they are, what they asked about and where they came from. Mark leads as contacted once you\'ve followed up.'),
    ],
    'admin.specialist-calls': [
        sidebar,
        step('filter', 'Filter by status', 'Show only Pending, Scheduled, Completed or Cancelled call requests.'),
        exportStep('the call requests'),
        table('Call requests, newest first, with when they were requested, the client\'s phone number and topic.'),
        step('row-status', 'Change the status', 'Moving a call to Scheduled or Cancelled emails the client and shows them a notification. Completed and Pending send nothing.', 'left'),
    ],
    'admin.intake-questions': [
        sidebar,
        step('page-title', 'Practice intake questions', 'The workflow questions clients answer one at a time in the intake wizard.'),
        step('sections', 'Sections', 'Questions are grouped by section. Open a section to see and manage its questions.', 'top'),
    ],
    'admin.documents': [
        sidebar,
        step('filter', 'Filter documents', 'Narrow the list to Completed, Generating, Failed or Stale documents.'),
        table('Generated compliance documents across all clients. Stale documents need regenerating after a client changes their answers.'),
    ],
    'admin.packages': [
        sidebar,
        step('new', 'New package', 'Create a package with its pricing and included document types.'),
        table('Each package with its billing, annual and monthly price. Click the status badge to show or hide it on the public pricing page.'),
    ],
    'admin.discount-codes': [
        sidebar,
        step('new', 'New discount code', 'Create a percentage, fixed-amount or free-trial code.'),
        table('Every code with its value, expiry and usage so far. Click the status badge to switch a code on or off, "Send" to email it to a lead, or the icons to edit or delete it.'),
    ],
    'admin.users': [
        sidebar,
        step('filter', 'Filter by role', 'Show only clients or only admins.'),
        search('a user by name or email'),
        exportStep('the users'),
        step('new', 'Add a user', 'Create a client or admin account.'),
        table('All accounts. Use the pencil to edit a user\'s details or role, or the bin to delete them.'),
        step('row-packages', 'Practice & packages', 'The packages each client currently has, grouped by practice. Trials and plans due to end are labelled; talkEHR and CareCloud clients can have several practices.', 'top'),
    ],
    'admin.payment-logs': [
        sidebar,
        step('filter', 'Filter by status', 'Show only successful or declined payment attempts.'),
        search('a payment by email, name or transaction ID'),
        exportStep('the payment logs'),
        table('Every payment attempt with its gateway response. Open a row for the full detail.'),
    ],
    'admin.activity-log': [
        sidebar,
        step('filter', 'Filter by event type', 'Narrow the log to one kind of event, such as submissions, document generation, leads or LMS provisioning.'),
        search('an event by type or description'),
        exportStep('the activity log'),
        table('A running record of what happened, who did it and when, including who approved each document for generation. LMS failures show up here too.'),
    ],
};

// Pages without their own tour still get a short orientation.
const FALLBACK = [sidebar, bell, account];

const isVisible = (selector) => {
    const el = document.querySelector(selector);

    return el !== null && el.getClientRects().length > 0;
};

export async function startAdminTour({ auto = false } = {}) {
    if (auto) {
        try {
            if (localStorage.getItem(SEEN_KEY)) {
                return;
            }
        } catch (e) {
            // storage unavailable: still offer the tour this once
        }
    }

    const page = document.body.dataset.adminPage;
    const steps = (TOURS[page] ?? FALLBACK).filter((s) => isVisible(s.element));

    if (steps.length === 0) {
        return;
    }

    const [{ driver }] = await Promise.all([import('driver.js'), import('driver.js/dist/driver.css')]);

    const markSeen = () => {
        try {
            localStorage.setItem(SEEN_KEY, '1');
        } catch (e) {
            // ignore
        }
    };

    driver({
        animate: true,
        smoothScroll: true,
        showProgress: true,
        allowClose: true,
        overlayOpacity: 0.6,
        stagePadding: 6,
        stageRadius: 14,
        popoverClass: 'empower-tour',
        nextBtnText: 'Next &rarr;',
        prevBtnText: '&larr; Back',
        doneBtnText: 'Done',
        progressText: '{{current}} of {{total}}',
        steps,
        onDestroyed: markSeen,
    }).drive();
}

window.startAdminTour = startAdminTour;
