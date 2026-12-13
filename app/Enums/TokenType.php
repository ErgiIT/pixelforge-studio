<?php

namespace App\Enums;

/**
 * The values are Pixelforge's keys, used in both `usage` and `rates`.
 */
enum TokenType: string
{
    case InputText = 'input_text_tokens';
    case InputImage = 'input_image_tokens';
    case Output = 'output_tokens';
    case Reasoning = 'reasoning_tokens';
}
