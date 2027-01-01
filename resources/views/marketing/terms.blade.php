@php
    $appName = config('app.name', 'Edutech');
    $trialDays = (int) config('schools.trial_days', 30);
    $contactEmail = (string) config('marketing.contact_email');
@endphp

<x-marketing.legal-page
    :title="__('Terms of Service')"
    :description="__('The terms that apply when a school uses :app.', ['app' => $appName])"
>
    <x-marketing.legal-section title="About these terms">
        <p>These terms are an agreement between {{ $appName }} and the school that registers an account. By registering a school, or by accepting an invitation to join one, you agree to them on the school’s behalf or as its user.</p>
    </x-marketing.legal-section>

    <x-marketing.legal-section title="Your account and free trial">
        <p>Each new school gets a free {{ $trialDays }}-day trial. When the trial ends, the school is paused until it chooses a plan, and its data stays saved.</p>
    </x-marketing.legal-section>

    <x-marketing.legal-section title="Plans and payment">
        <p>Plans, prices, and payment terms will be confirmed in the final version of these terms and shared with each school before its trial ends.</p>
    </x-marketing.legal-section>

    <x-marketing.legal-section title="The school’s responsibilities">
        <ul>
            <li>Keep the information you enter accurate and up to date.</li>
            <li>Give access only to people who work for the school, or to parents for their own children.</li>
            <li>Obtain any consent the law requires before recording personal data about students, guardians, or staff.</li>
            <li>Keep passwords private, and turn on two-factor login{{ \Laravel\Fortify\Features::canManagePasskeys() ? ' or passkeys' : '' }} where you can.</li>
        </ul>
    </x-marketing.legal-section>

    <x-marketing.legal-section title="Acceptable use">
        <p>Do not use {{ $appName }} to break the law, to store content you have no right to store, to try to get around its security, or to give access to people outside your school.</p>
    </x-marketing.legal-section>

    <x-marketing.legal-section title="Your data">
        <p>The school owns the data it enters. You can ask us for a copy of your school’s records. Our <a href="{{ route('marketing.privacy') }}" class="font-medium text-violet-600 hover:underline dark:text-violet-400">Privacy Policy</a> explains how we handle personal data.</p>
    </x-marketing.legal-section>

    <x-marketing.legal-section title="Availability and support">
        <p>We work to keep {{ $appName }} available at all times and will tell school owners about planned maintenance in advance where we can.</p>
    </x-marketing.legal-section>

    <x-marketing.legal-section title="Ending the service">
        <p>A school can stop using {{ $appName }} at any time. We may suspend an account that breaks these terms. What happens to a closed school’s data is explained in the Privacy Policy.</p>
    </x-marketing.legal-section>

    <x-marketing.legal-section title="Liability">
        <p>Limits on liability will be set out in the final version of these terms.</p>
    </x-marketing.legal-section>

    <x-marketing.legal-section title="Governing law">
        <p>These terms are governed by the laws of India. The courts that will hear any dispute will be named in the final version of these terms.</p>
    </x-marketing.legal-section>

    <x-marketing.legal-section title="Changes and contact">
        <p>When we change these terms, we will update the version shown at the top of this page and tell school owners before the changes take effect. Questions? Write to <a href="mailto:{{ $contactEmail }}" class="font-medium text-violet-600 hover:underline dark:text-violet-400">{{ $contactEmail }}</a>.</p>
    </x-marketing.legal-section>
</x-marketing.legal-page>
