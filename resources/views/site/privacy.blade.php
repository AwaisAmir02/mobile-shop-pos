@php($contact = config('site.contact'))
<x-site.legal-page title="Privacy Policy" route="site.privacy" updated="23 December 2026"
    lead="What {{ config('app.name') }} collects, why, who it is shared with, and the extra care taken with children's and patients' records.">
    <div>
        <h2>Two kinds of data</h2>
        <ul>
            <li><strong>About the businesses that use the app</strong> (the owner and staff): names, phone numbers, email addresses,
                logins, the plan and its payments. We are responsible for this data.</li>
            <li><strong>That a business keeps in the app</strong> about its own customers, suppliers, staff, students or patients. The
                business is responsible for it (the data controller). We keep and process it only to run that business's account, on
                its instructions, and never use it for our own marketing or sell it.</li>
        </ul>
    </div>
    <div>
        <h2>What we use it for</h2>
        <ul>
            <li>To provide the app: signing in, keeping records, printing and sharing bills, sending the messages a business chooses to send.</li>
            <li>To bill for plans, give support when asked, keep the service secure and fix problems.</li>
            <li>To tell a business about its account (renewals, payments, important changes). Not to advertise to its customers.</li>
        </ul>
    </div>
    <div>
        <h2>Who it is shared with</h2>
        <p>Only the services needed to run the features a business turns on: hosting and storage, email delivery, WhatsApp
            (Meta) and SMS for messages, payment gateways for online payments, and couriers or marketplaces a business connects. Each
            receives only what its job needs. We share data with authorities only when the law requires it.</p>
    </div>
    <div>
        <h2>How it is kept safe</h2>
        <ul>
            <li>Every business's data is kept apart from every other's, and each person sees only what their role allows.</li>
            <li>The most sensitive details (identity card numbers, health records, home addresses) are encrypted in the database.
                Files such as photos and reports are kept privately and shown only to people allowed to see them.</li>
            <li>Connections to the app are encrypted.</li>
        </ul>
    </div>
    <div>
        <h2>Children's records (schools and academies)</h2>
        <p>A school is responsible for its students' records. A child's attendance and results open on the family's link only with a
            code sent to the family's phone on file. Children are never sent marketing, and their records are never used for advertising.</p>
    </div>
    <div>
        <h2>Patients' records (clinics and hospitals)</h2>
        <ul>
            <li>A clinic or hospital is responsible for its patients' records. Clinical records are open only to clinical staff (a doctor can
                be limited to their own patients), behind two-step sign-in, and every view, print and change is logged.</li>
            <li>A signed record is never silently changed: a correction is kept beside the original.</li>
            <li>A patient opens their own prescriptions and reports online only with a code sent to their own phone (a child's goes to the
                guardian). Messages to patients never name a diagnosis, medicine, test or result, and patients are never sent marketing or
                review requests.</li>
            <li>Patient records are kept indefinitely and never deleted automatically, because they may be needed years later. An adult
                patient can ask the clinic for a copy, a correction, or for their records to be deleted; deletion is done on request once the
                clinic confirms there is no legal reason to keep them.</li>
        </ul>
    </div>
    <div>
        <h2>How long data is kept</h2>
        <p>Records are kept while the business's account is open, because they are its accounts and history. When a business asks for its
            account to be deleted, its data is deleted, after any period the law requires records to be kept for.</p>
    </div>
    <div>
        <h2>Your choices</h2>
        <p>If a business holds your data (you are its customer, a student's parent or a patient), ask that business first: it decides about
            its records. Owners and staff can ask us for a copy of, or a correction to, their own account details. Write to
            <a href="mailto:{{ $contact['email'] }}" class="font-semibold text-brand-700 hover:underline">{{ $contact['email'] }}</a>.</p>
    </div>
    <div>
        <h2>Changes</h2>
        <p>If this policy changes, we will update this page and say so in the app before an important change applies.</p>
    </div>
</x-site.legal-page>
