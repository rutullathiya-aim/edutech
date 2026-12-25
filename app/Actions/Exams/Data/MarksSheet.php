<?php

namespace App\Actions\Exams\Data;

use Illuminate\Support\Collection;

readonly class MarksSheet
{
    /**
     * @param  Collection<int, MarksSheetRow>  $rows
     */
    public function __construct(
        public Collection $rows,
    ) {}

    /**
     * Get every row's canonical cells, keyed by enrollment ULID and then paper part ULID.
     *
     * @return array<string, array<string, string>>
     */
    public function cells(): array
    {
        $cells = [];

        foreach ($this->rows as $row) {
            $cells[$row->enrollmentId] = $row->cells;
        }

        return $cells;
    }

    /**
     * Count the students whose every paper part is filled in.
     */
    public function completeCount(): int
    {
        return $this->rows->filter(static fn (MarksSheetRow $row): bool => $row->isComplete())->count();
    }
}
