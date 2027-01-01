@php
    $appName = config('app.name', 'Edutech');
    $contactEmail = (string) config('marketing.contact_email');
@endphp

<x-marketing.legal-page
    :title="__('Privacy Policy')"
    :description="__('How :app collects, uses, and protects personal data for schools, staff, students, and parents.', ['app' => $appName])"
>
    <x-marketing.legal-section title="Who we are">
        <p>{{ $appName }} provides school management software to schools in India. This policy explains what personal data we handle on our website and in the {{ $appName }} app, why we handle it, and the choices you have.</p>
    </x-marketing.legal-section>

    <x-marketing.legal-section title="The school’s role and ours">
        <p>Each school decides what it records about its students, guardians, and staff. For those records the school is the Data Fiduciary under the Digital Personal Data Protection Act, 2023, and {{ $appName }} processes the data on the school’s behalf as its Data Processor.</p>
        <p>For school owner accounts, website enquiries, and the security of the service, {{ $appName }} decides how the data is used.</p>
    </x-marketing.legal-section>

    <x-marketing.legal-section title="What we collect">
        <ul>
            <li>School details, such as the school’s name, city, state, and board.</li>
            <li>Account details for staff and parents, such as name, email address, mobile number, and role.</li>
            <li>Records a school enters, such as admissions, guardians, attendance, and fees. Statutory details such as APAAR ID and UDISE+ PEN are shown only to staff the school allows, and only the last 4 digits of an Aadhaar number are stored.</li>
            <li>Security and usage records, such as sign-in times, changes made in the app, IP address, and browser type.</li>
        </ul>
    </x-marketing.legal-section>

    <x-marketing.legal-section title="Children’s data">
        <p>Most student records belong to children. Schools are responsible for obtaining verifiable consent from a parent or lawful guardian where the law requires it. We never use children’s data for advertising, behavioural monitoring, or profiling.</p>
    </x-marketing.legal-section>

    <x-marketing.legal-section title="How we use personal data">
        <ul>
            <li>To provide the service the school has signed up for.</li>
            <li>To keep accounts secure, for example with two-factor login, {{ \Laravel\Fortify\Features::canManagePasskeys() ? 'passkeys, ' : '' }}and limits on repeated sign-in attempts.</li>
            <li>To answer support requests and send important notices about the service.</li>
            <li>To meet our legal obligations.</li>
        </ul>
        <p>We do not sell personal data.</p>
    </x-marketing.legal-section>

    <x-marketing.legal-section title="Who we share it with">
        <p>We share personal data only with service providers that help us run {{ $appName }}, such as hosting and email delivery, under contracts that require them to protect it, or when the law requires us to.</p>
    </x-marketing.legal-section>

    <x-marketing.legal-section title="How we protect it">
        <p>Each school’s records are kept separate, staff see only what their role allows, sensitive student details have their own permission, and changes to attendance, fee receipts, and staff roles are logged.</p>
    </x-marketing.legal-section>

    <x-marketing.legal-section title="How long we keep it">
        <p>We keep a school’s data while its account is open. When a school closes its account, we delete its data after a period that will be confirmed in the final version of this policy, unless the law requires us to keep it longer.</p>
    </x-marketing.legal-section>

    <x-marketing.legal-section title="Your rights">
        <p>You can ask to access, correct, or erase your personal data, to have a grievance addressed, and to nominate someone to act for you. Students, parents, and staff should first contact their school, which controls their records. You can also write to us.</p>
    </x-marketing.legal-section>

    <x-marketing.legal-section title="Grievance officer and contact">
        <p>Grievance officer: to be appointed.</p>
        <p>Email: <a href="mailto:{{ $contactEmail }}" class="font-medium text-violet-600 hover:underline dark:text-violet-400">{{ $contactEmail }}</a></p>
    </x-marketing.legal-section>

    <x-marketing.legal-section title="Changes to this policy">
        <p>When we change this policy, we will update the version shown at the top of this page and tell school owners about important changes before they take effect.</p>
    </x-marketing.legal-section>
</x-marketing.legal-page>
