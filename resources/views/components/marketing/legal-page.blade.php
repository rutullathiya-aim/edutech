@props([
    'title',
    'description',
])

{{-- Draft legal pages stay out of search results until the final, reviewed text replaces them. --}}
<x-layouts::marketing :title="$title" :description="$description" :noindex="true">
    <article class="mx-auto max-w-3xl px-6 py-16 sm:py-20 lg:px-8">
        <header class="border-b border-zinc-200 pb-8 dark:border-white/10">
            <p class="text-sm font-semibold text-violet-600 dark:text-violet-400">{{ __('Legal') }}</p>
            <h1 class="mt-2 text-4xl font-semibold tracking-tight text-zinc-900 dark:text-white">{{ $title }}</h1>
            <p class="mt-4 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Version :version', ['version' => config('schools.terms_version')]) }}</p>
        </header>

        <flux:callout
            class="mt-8"
            variant="warning"
            icon="exclamation-triangle"
            :heading="__('Draft for legal review')"
            :text="__('This page is a placeholder outline, not final legal text. Replace it with wording approved by your lawyer before the site goes live.')"
            data-test="legal-draft-notice"
        />

        <div class="mt-10 space-y-10">
            {{ $slot }}
        </div>
    </article>
</x-layouts::marketing>
