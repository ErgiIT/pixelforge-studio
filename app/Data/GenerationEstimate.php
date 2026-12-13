<?php

namespace App\Data;

/**
 * Amounts in nanodollars. "charge" amounts include our markup; "provider" amounts don't.
 */
final readonly class GenerationEstimate
{
    public function __construct(
        public TokenUsage $expectedTokens,
        public TokenUsage $maxTokens,
        public int $expectedProviderNano,
        public int $maxProviderNano,
        public int $expectedChargeNano,
        public int $maxChargeNano,
    ) {}
}
