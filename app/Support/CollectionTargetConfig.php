<?php

namespace App\Support;

final class CollectionTargetConfig
{
    public const SOURCE_CONFIGURED = 'configured';
    public const SOURCE_NONE = 'none';

    public function __construct(
        public readonly float $target,
        public readonly string $roundingPreference,
        public readonly string $source,
        public readonly ?string $effectiveDate = null,
    ) {}
}
