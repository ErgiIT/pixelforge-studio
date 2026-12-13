// Live preview of App\Actions\Pricing\EstimateGenerationCost.
// Integers only (BigInt), so it gives the same nanodollars as PHP.
// The server recomputes the estimate on submit; this one never decides what anyone pays.

export type TokenType = 'input_text_tokens' | 'input_image_tokens' | 'output_tokens' | 'reasoning_tokens';

export const TOKEN_TYPES: TokenType[] = ['input_text_tokens', 'input_image_tokens', 'output_tokens', 'reasoning_tokens'];

export interface EstimatorConfig {
    nano_per_token: Record<TokenType, string>;
    rates: Record<TokenType, string>;
    characters_per_text_token: number;
    text_token_variance_percent: number;
    tokens_per_reference_image: number;
    output: Record<string, Record<string, number>>;
    reasoning: Record<string, { min: number; max: number }>;
    markup_percent: number;
}

export type TokenCounts = Record<TokenType, number>;

export interface Estimate {
    expectedTokens: TokenCounts;
    maxTokens: TokenCounts;
    expectedChargeNano: bigint;
    maxChargeNano: bigint;
}

/** Unicode characters, like PHP mb_strlen (not UTF-16 units like string.length). */
export function characterCount(text: string): number {
    return [...text].length;
}

const ceilDiv = (a: bigint, b: bigint): bigint => (a + b - 1n) / b;

function providerCostNano(tokens: TokenCounts, config: EstimatorConfig): bigint {
    return TOKEN_TYPES.reduce((sum, type) => sum + BigInt(tokens[type]) * BigInt(config.nano_per_token[type]), 0n);
}

/** ceil(cost × (100 + markup) / 100), same as PHP ApplyMarkup. */
function withMarkup(costNano: bigint, config: EstimatorConfig): bigint {
    return ceilDiv(costNano * BigInt(100 + config.markup_percent), 100n);
}

export function estimate(config: EstimatorConfig, prompt: string, quality: string, size: string, referenceImageCount: number): Estimate {
    const expectedText = ceilDiv(BigInt(characterCount(prompt)), BigInt(config.characters_per_text_token));
    const maxText = ceilDiv(expectedText * BigInt(100 + config.text_token_variance_percent), 100n);

    const image = referenceImageCount * config.tokens_per_reference_image;
    const output = config.output[quality][size];
    const { min, max } = config.reasoning[quality];

    const expectedTokens: TokenCounts = {
        input_text_tokens: Number(expectedText),
        input_image_tokens: image,
        output_tokens: output,
        reasoning_tokens: Number(ceilDiv(BigInt(min + max), 2n)),
    };

    const maxTokens: TokenCounts = {
        ...expectedTokens,
        input_text_tokens: Number(maxText),
        reasoning_tokens: max,
    };

    return {
        expectedTokens,
        maxTokens,
        expectedChargeNano: withMarkup(providerCostNano(expectedTokens, config), config),
        maxChargeNano: withMarkup(providerCostNano(maxTokens, config), config),
    };
}
