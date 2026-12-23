@php($contact = config('site.contact'))
<x-site.legal-page title="Terms of Service" route="site.terms" updated="23 December 2026"
    lead="The terms on which a business uses {{ config('app.name') }}: what we provide, what you are responsible for, and what happens to your account.">
    <div>
        <h2>Who these terms are between</h2>
        <p>{{ config('app.name') }} is business software provided from Pakistan. These terms are between us and the business that signs up
            (“you”), and they cover everyone you give a login to. By creating an account you agree to them for your business.</p>
    </div>
    <div>
        <h2>The service</h2>
        <ul>
            <li>We provide the app as it is offered on your plan, on the web, and keep it running with reasonable care.
                We may improve or change features; we will not take away a paid feature during a period you have already paid for.</li>
            <li>Some features connect to services run by others (WhatsApp, payment gateways, couriers, marketplaces, SMS). Those are
                governed by their own terms, and they can change or stop on their side.</li>
            <li>The app helps you keep records and do your accounts. It does not give legal, tax, accounting or medical advice, and
                you remain responsible for the figures you file and the decisions you make with it.</li>
        </ul>
    </div>
    <div>
        <h2>Your account and your staff</h2>
        <ul>
            <li>Keep your login details safe. You are responsible for what is done under your account, including by staff you add,
                and for giving each person only the access they need.</li>
            <li>The information you enter is yours. You are responsible for having the right to keep it, and for its accuracy.</li>
            <li>Do not use the app for anything unlawful, to send messages people have not agreed to receive, or to try to reach
                another business's data.</li>
        </ul>
    </div>
    <div>
        <h2>Your customers' data</h2>
        <p>When you keep records about your customers, students or patients, you are responsible for them (the data controller), and we
            keep and process them only to run your account. Our <a href="{{ route('site.privacy') }}" class="font-semibold text-brand-700 hover:underline">Privacy Policy</a>
            explains this, including the extra care taken with children's and patients' records.</p>
    </div>
    <div>
        <h2>Plans, trials and payment</h2>
        <ul>
            <li>Prices and what each plan includes are on the <a href="{{ route('site.pricing') }}" class="font-semibold text-brand-700 hover:underline">pricing page</a>.
                A trial lasts as long as it says when it starts.</li>
            <li>Plans are paid in advance for each period. If a payment is not made, the account may be limited to viewing until it
                is, and your records are kept in the meantime.</li>
            <li>Fees already paid for a period are not refunded for that period, unless the law requires it or we agree otherwise.</li>
        </ul>
    </div>
    <div>
        <h2>Closing your account</h2>
        <p>You can stop using the app at any time. You can ask us for a copy of your records before your account is closed. When a
            business asks for its account to be deleted, its data is deleted, after any period the law requires us to keep records
            for. We may suspend or close an account that breaks these terms, after telling you where we reasonably can.</p>
    </div>
    <div>
        <h2>Limits on responsibility</h2>
        <p>We work to keep the app accurate and available, but we cannot promise it will never be interrupted or contain a mistake.
            As far as the law allows, we are not responsible for indirect losses such as lost profit, and our total responsibility is
            limited to what you paid us in the twelve months before the claim. Nothing here limits what cannot be limited by law.</p>
    </div>
    <div>
        <h2>Changes and contact</h2>
        <p>If we change these terms, we will update this page and tell you of any important change before it applies. These terms are
            governed by the laws of Pakistan. Questions: <a href="mailto:{{ $contact['email'] }}" class="font-semibold text-brand-700 hover:underline">{{ $contact['email'] }}</a>.</p>
    </div>
</x-site.legal-page>
