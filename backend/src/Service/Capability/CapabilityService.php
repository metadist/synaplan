<?php

namespace App\Service\Capability;

use App\Model\FileTypes;
use App\Service\File\FileStorageService;
use App\Service\Summary\SummaryOptions;

/**
 * Assembles the public capability descriptor consumed by external
 * integrations (synaplan-nextcloud, synaplan-opencloud, future clients)
 * so they can discover supported file formats, languages and summary
 * options at runtime instead of hardcoding drifting lists (#676).
 *
 * File formats come from {@see FileTypes}, the size limit from
 * {@see FileStorageService}, summary and language options from
 * {@see SummaryOptions}.
 */
final readonly class CapabilityService
{
    /**
     * Build the capability descriptor.
     *
     * @return array{
     *     file_formats: array<string, list<string>>,
     *     languages: list<string>,
     *     summary: array{types: list<string>, lengths: list<string>, focus_areas: list<string>},
     *     max_file_size_bytes: int
     * }
     */
    public function getCapabilities(): array
    {
        return [
            'file_formats' => $this->categorizedFileFormats(),
            'languages' => SummaryOptions::LANGUAGES,
            'summary' => [
                'types' => SummaryOptions::TYPES,
                'lengths' => SummaryOptions::LENGTHS,
                'focus_areas' => SummaryOptions::FOCUS_AREAS,
            ],
            'max_file_size_bytes' => FileStorageService::getMaxFileSize(),
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    private function categorizedFileFormats(): array
    {
        return FileTypes::capabilityGroups();
    }
}
