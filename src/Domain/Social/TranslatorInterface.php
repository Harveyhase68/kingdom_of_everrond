<?php

declare(strict_types=1);

namespace Everrond\Domain\Social;

/**
 * Pluggable message translation adapter interface (LibreTranslate, DeepL, or offline fallback).
 */
interface TranslatorInterface
{
    public function providerName(): string;

    public function translate(string $text, string $sourceLang, string $targetLang): string;
}
