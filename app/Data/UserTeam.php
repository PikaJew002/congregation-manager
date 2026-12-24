<?php

namespace App\Data;

readonly class UserTeam
{
    /**
     * @param  array{url: string, width: int, height: int, backdrop: string|null}|null  $logo
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $slug,
        public bool $isPersonal,
        public ?string $role,
        public ?string $roleLabel,
        public ?bool $isCurrent = null,
        public string $timezone = 'America/New_York',
        public ?array $logo = null,
    ) {
        //
    }
}
