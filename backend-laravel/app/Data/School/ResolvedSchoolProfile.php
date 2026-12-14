<?php

namespace App\Data\School;

final readonly class ResolvedSchoolProfile
{
    public function __construct(
        public string $id,
        public string $name,
        public ?string $shortName,
        public ?string $address,
        public ?string $nsm,
        public ?string $npsn,
        public ?string $phone,
        public ?string $email,
        public ?string $logoPath,
        public ?string $documentLogoPath,
        public ?string $faviconPath,
        public string $source,
    ) {
    }

    /** @return array<string, string|null> */
    public function brandingPaths(): array
    {
        return [
            'logo_path' => $this->logoPath,
            'document_logo_path' => $this->documentLogoPath,
            'favicon_path' => $this->faviconPath,
        ];
    }
}
