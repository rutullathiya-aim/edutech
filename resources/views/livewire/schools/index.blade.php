<section class="w-full">
    @if ($this->schools->isEmpty())
        <div class="mx-auto flex w-full max-w-md flex-1 items-center justify-center py-12">
            <flux:card class="w-full p-8 text-center">
                <div class="mx-auto mb-4 flex size-12 items-center justify-center rounded-full bg-zinc-100 text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300">
                    <flux:icon.building-office-2 class="size-6" />
                </div>

                <flux:heading size="lg">{{ __("You're not part of any school yet") }}</flux:heading>

                <flux:text class="mt-2">
                    {{ __('Once a school administrator invites you and activates your membership, your school will appear here.') }}
                </flux:text>

                <div class="mt-6 flex justify-center">
                    <flux:button :href="route('profile.edit')" variant="ghost" wire:navigate>
                        {{ __('Account settings') }}
                    </flux:button>
                </div>
            </flux:card>
        </div>
    @else
        <div>
            <flux:heading size="xl">{{ __('Select a school') }}</flux:heading>
            <flux:subheading>{{ __('Choose a school to open its dashboard.') }}</flux:subheading>
        </div>

        <div class="mt-5 grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($this->schools as $school)
                <flux:card wire:key="school-{{ $school->id }}" class="flex flex-col gap-5 p-4">
                    <div class="relative overflow-hidden rounded-lg">
                        <img
                            src="{{ asset('images/school-place-holder.webp') }}"
                            alt=""
                            class="h-44 w-full object-cover"
                        />
                    </div>

                    <div class="flex items-center gap-3.5">
                        <flux:avatar
                            icon="academic-cap"
                            color="auto"
                            :color:seed="$school->id"
                            :src="$school->logo_path ? \Illuminate\Support\Facades\Storage::url($school->logo_path) : null"
                            class="size-11 shrink-0"
                        />
                        <div class="min-w-0">
                            <flux:heading size="lg" class="truncate">{{ $school->name }}</flux:heading>

                            @if ($school->location !== '')
                                <flux:text class="mt-0.5 flex items-center gap-1 truncate text-sm">
                                    <flux:icon.map-pin variant="micro" class="shrink-0" />
                                    <span class="truncate">{{ $school->location }}</span>
                                </flux:text>
                            @endif
                        </div>
                    </div>

                    <div class="mt-auto">
                        <flux:button
                            variant="primary"
                            icon:trailing="arrow-right"
                            :href="route('dashboard', ['school' => $school->id])"
                            class="w-full"
                            wire:navigate
                        >
                            {{ __('Open dashboard') }}
                        </flux:button>
                    </div>
                </flux:card>
            @endforeach
        </div>
    @endif
</section>
