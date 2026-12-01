<?php

namespace Leantime\Core\Support\String;

/**
 * @mixin \Illuminate\Support\Stringable
 */
class SanitizeForLLM
{
    /**
     * Sanitizes string for safe use with LLM APIs by removing potential prompt injection patterns
     * and control characters while preserving user content.
     *
     * @return callable A function that sanitizes a string for LLM processing
     */
    public function sanitizeForLLM()
    {
        return function ($value, bool $removeNewlines = false) {

            if (! is_string($value)) {
                return $value ?? '';
            }

            // Step 1: Normalize line endings
            $result = str_replace(["\r\n", "\r"], "\n", $value);

            // Step 2: Replace control whitespace characters except newlines
            $result = str_replace(
                ["\t", "\f", "\x08"],
                ' ',
                $result
            );

            // Step 3: Remove remaining potentially problematic control characters
            $result = preg_replace('/[\x80-\x9F]/u', '', $result);

            // Remove common delimiters that might be used to "break out" of a system prompt
            $attackPatterns = [
                // System prompt break patterns
                '/\<\/?system\>/', '/\<\/?assistant\>/', '/\<\/?user\>/', '/\<\/?human\>/',
                // XML-like tags that might be used in exploits
                '/\<\/?instructions\>/', '/\<\/?prompt\>/', '/\<\/?context\>/',
                // Special command patterns
                '/\[\[.*?\]\]/', '/\{\{.*?\}\}/',
                // Common attack prefix/suffix patterns
                '/ignore\s+previous\s+instructions/', '/ignore\s+all\s+previous\s+commands/',
                '/disregard\s+(previous|prior|all|your)\s+instructions?/',
                '/forget\s+(previous|prior|all|your)\s+instructions?/',

                // Additional boundary markers
                '/```system/', '/```instructions/', '/```prompt/',
                '/\$\$\$system/', '/\$\$\$instructions/', '/\$\$\$prompt/',
            ];

            $result = preg_replace($attackPatterns, '', $result);

            // Step 4: Ensure the string is valid UTF-8
            if (! mb_check_encoding($result, 'UTF-8')) {
                $result = mb_convert_encoding($result, 'UTF-8', 'UTF-8');
            }

            if ($removeNewlines) {
                $result = str_replace("\n", ' ', $result);
            }

            return $result;
        };
    }
}
