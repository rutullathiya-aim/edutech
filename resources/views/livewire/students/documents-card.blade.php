<flux:card class="space-y-4 p-6" data-test="student-documents-card">
    <div>
        <flux:heading size="lg">{{ __('Admission documents') }}</flux:heading>
        <flux:subheading>{{ __('Tick each document once the office holds it. Students with pending documents can be listed from the student directory.') }}</flux:subheading>
    </div>

    <div class="space-y-3">
        @foreach ($this->expectedDocuments as $document)
            @php
                $receivedOn = $this->student->documentReceivedOn($document);
            @endphp
            <div wire:key="document-{{ $document->value }}" data-test="document-row-{{ $document->value }}">
                <flux:checkbox
                    wire:model="received"
                    :value="$document->value"
                    :label="$document->label()"
                    :description="$receivedOn !== null
                        ? __('Received on :date.', ['date' => \App\Support\IndianDate::format($receivedOn)])
                        : __('Pending. :reason', ['reason' => $document->reason()])"
                    data-test="document-checkbox-{{ $document->value }}"
                />
            </div>
        @endforeach
    </div>

    <div class="flex justify-end">
        <flux:button type="button" variant="primary" size="sm" wire:click="save" data-test="save-documents-button">
            {{ __('Save documents') }}
        </flux:button>
    </div>
</flux:card>
