<?php

namespace App\Ai;

/**
 * Text of a stranger inside a prompt: a listing or a message to the bot. The model is told that
 * everything between the tags is data, so the text itself must not be able to close them.
 */
final class UntrustedText
{
    public static function wrap(string $tag, string $text): string
    {
        // Again and again: "</mess</message>age>" becomes a tag when the inner one is cut out
        do {
            $text = (string) preg_replace("~<\s*/?\s*{$tag}\b[^>]*>~iu", '', $text, count: $found);
        } while ($found > 0);

        return "<{$tag}>\n{$text}\n</{$tag}>";
    }
}
