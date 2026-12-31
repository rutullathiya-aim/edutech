<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading level="2" class="sr-only">{{ __('Profile settings') }}</flux:heading>

    <x-settings.layout :heading="__('Profile')" :subheading="__('Update your personal details, photo, contact information, and address')">
        <form wire:submit="updateProfileInformation" class="my-6 w-full space-y-6">
            @php($currentUser = $this->currentUser)
            @php($isMobileLocked = $currentUser->email === null)
            @php($isEmailRequired = ! ($currentUser->email === null && $currentUser->mobile_verified_at !== null))

            <div class="flex flex-col gap-4 sm:flex-row sm:items-center">
                <flux:avatar
                    size="xl"
                    :src="$photo instanceof \Livewire\Features\SupportFileUploads\TemporaryUploadedFile && str_starts_with((string) $photo->getMimeType(), 'image/') ? $photo->temporaryUrl() : $currentUser->avatarUrl()"
                    :name="$currentUser->name"
                    :initials="$currentUser->initials()"
                    class="shrink-0"
                />

                <div class="flex-1 space-y-2">
                    <flux:input
                        wire:model="photo"
                        :label="__('Profile photo')"
                        type="file"
                        accept="image/png,image/jpeg,image/webp"
                        data-test="profile-photo-input"
                    />
                    <div class="flex flex-wrap items-center gap-3">
                        <flux:text class="text-xs">{{ __('JPG, PNG, or WEBP up to 2 MB.') }}</flux:text>
                        @if ($currentUser->avatar_path !== null)
                            <flux:button
                                type="button"
                                size="xs"
                                variant="ghost"
                                wire:click="removeAvatar"
                                data-test="remove-avatar-button"
                            >
                                {{ __('Remove photo') }}
                            </flux:button>
                        @endif
                    </div>
                </div>
            </div>

            <flux:input wire:model="name" :label="__('Name')" type="text" required label:required="true" autofocus autocomplete="name" />

            <div>
                <flux:input
                    wire:model="email"
                    :label="__('Email')"
                    type="email"
                    :required="$isEmailRequired"
                    :label:required="$isEmailRequired"
                    autocomplete="email"
                />

                @if ($this->hasUnverifiedEmail)
                    <div>
                        <flux:text class="mt-4">
                            {{ __('Your email address is unverified.') }}

                            <flux:link class="text-sm cursor-pointer" wire:click.prevent="resendVerificationNotification">
                                {{ __('Click here to re-send the verification email.') }}
                            </flux:link>
                        </flux:text>
                    </div>
                @endif
            </div>

            <flux:input
                wire:model="mobile"
                :label="__('Mobile number')"
                type="tel"
                placeholder="+91 98765 43210"
                autocomplete="tel"
                :disabled="$isMobileLocked"
                :description:trailing="$isMobileLocked ? __('Contact your school admin to update mobile login recovery.') : null"
            />

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:select wire:model="gender" :label="__('Gender')">
                    <flux:select.option value="">{{ __('Select gender') }}</flux:select.option>
                    @foreach (\App\Enums\Gender::cases() as $genderOption)
                        <flux:select.option :value="$genderOption->value">{{ $genderOption->label() }}</flux:select.option>
                    @endforeach
                </flux:select>

                <x-date-picker wire:model="date_of_birth" :label="__('Date of birth')" />
            </div>

            <flux:select wire:model="blood_group" :label="__('Blood group')">
                <flux:select.option value="">{{ __('Select blood group') }}</flux:select.option>
                @foreach (\App\Enums\BloodGroup::cases() as $bloodGroupOption)
                    <flux:select.option :value="$bloodGroupOption->value">{{ $bloodGroupOption->label() }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:input wire:model="address_line" :label="__('Address line')" type="text" placeholder="House / Flat, Society, Street" autocomplete="street-address" />

            <div class="grid gap-4 sm:grid-cols-3">
                <flux:input wire:model="city" :label="__('City')" type="text" placeholder="Ahmedabad" autocomplete="address-level2" />

                <flux:select wire:model="state" :label="__('State')">
                    <flux:select.option value="">{{ __('Select state') }}</flux:select.option>
                    @foreach (\App\Enums\IndianState::cases() as $stateOption)
                        <flux:select.option :value="$stateOption->value">{{ $stateOption->value }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:input wire:model="pincode" :label="__('Pincode')" type="text" maxlength="6" placeholder="380001" autocomplete="postal-code" />
            </div>

            <div class="flex items-center gap-4">
                <flux:button variant="primary" type="submit" data-test="save-profile-button">{{ __('Save') }}</flux:button>
            </div>
        </form>

        @if ($this->showDeleteUser)
            <livewire:settings.delete-user-form />
        @endif
    </x-settings.layout>
</section>
