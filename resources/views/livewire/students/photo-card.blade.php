<flux:card class="space-y-4 p-6" data-test="student-photo-card">
    <div>
        <flux:heading size="lg">{{ __('Photo') }}</flux:heading>
        <flux:subheading>{{ __('Used on ID cards and registers. Only staff who can see this student can see the photo.') }}</flux:subheading>
    </div>

    <div class="flex flex-col gap-4 sm:flex-row sm:items-center">
        <flux:avatar
            size="xl"
            :src="$photo instanceof \Livewire\Features\SupportFileUploads\TemporaryUploadedFile && str_starts_with((string) $photo->getMimeType(), 'image/') ? $photo->temporaryUrl() : $this->student->photoUrl()"
            :name="$this->student->name"
            :initials="$this->student->initials()"
            color="auto"
            class="shrink-0"
            data-test="student-photo-preview"
        />

        <div class="flex-1 space-y-2">
            <flux:input
                wire:model="photo"
                :label="__('Choose a photo')"
                type="file"
                accept="image/png,image/jpeg,image/webp"
                data-test="student-photo-input"
            />

            <flux:text class="text-xs">{{ __('JPG, PNG or WEBP up to 2 MB.') }}</flux:text>

            <div class="flex flex-wrap items-center gap-2">
                <flux:button
                    type="button"
                    size="sm"
                    variant="primary"
                    wire:click="save"
                    wire:loading.attr="disabled"
                    wire:target="photo,save"
                    data-test="save-photo-button"
                >
                    {{ __('Save photo') }}
                </flux:button>

                @if ($this->student->photo_path !== null)
                    <flux:button
                        type="button"
                        size="sm"
                        variant="ghost"
                        wire:click="remove"
                        wire:confirm="{{ __('Remove this student\'s photo?') }}"
                        data-test="remove-photo-button"
                    >
                        {{ __('Remove photo') }}
                    </flux:button>
                @endif
            </div>
        </div>
    </div>
</flux:card>
