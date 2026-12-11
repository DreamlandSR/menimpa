<?php

namespace App\Services\Projects;

/**
 * Ringkasan pembersihan (pratinjau atau hasil).
 */
final readonly class PruneSummary
{
    /**
     * @param  list<string>  $projectIds
     * @param  list<string>  $orphanDirectories
     */
    public function __construct(
        public array $projectIds,
        public array $orphanDirectories,
        public int $files,
        public int $bytes,
    ) {}

    /**
     * @return array{projects: int, orphan_directories: int, files: int, bytes: int}
     */
    public function toArray(): array
    {
        return [
            'projects' => count($this->projectIds),
            'orphan_directories' => count($this->orphanDirectories),
            'files' => $this->files,
            'bytes' => $this->bytes,
        ];
    }

    public function isEmpty(): bool
    {
        return $this->projectIds === [] && $this->orphanDirectories === [];
    }
}
