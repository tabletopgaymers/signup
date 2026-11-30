<?php

namespace App\Services;

use DOMDocument;
use DOMNode;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

class WinnerMessage
{
    public const CODES = ['first-name', 'last-name', 'event-name'];

    public const MAX_HTML_LENGTH = 12000;

    private const TOKEN = '/(?<!\[)\[\[([a-z]+(?:-[a-z]+)*)\]\](?!\])/i';

    /** Validate the submitted subset before sanitizing or storing a reusable message snapshot. */
    public function fromRequest(Request $request): array
    {
        $message = $request->validate([
            'subject' => ['required', 'string', 'max:200', 'not_regex:/\p{Cc}/u'],
            'html' => ['required', 'string', 'max:'.self::MAX_HTML_LENGTH],
        ]);

        $this->validateCodes($message['subject'], 'subject');
        $document = $this->parseFragment($message['html']);
        $this->validateTextNodes($document->documentElement);

        $config = (new HtmlSanitizerConfig)->withMaxInputLength(self::MAX_HTML_LENGTH * 4)->allowLinkSchemes(['http', 'https', 'mailto']);
        foreach (['p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'ol', 'ul', 'li', 'blockquote'] as $element) {
            $config = $config->allowElement($element);
        }
        $html = trim((new HtmlSanitizer($config->allowElement('a', ['href'])))->sanitize($message['html']));
        $html = $this->canonicalHtml($html);
        if (mb_strlen($html) > self::MAX_HTML_LENGTH) {
            throw ValidationException::withMessages(['html' => 'Shorten the message body so its formatted HTML is at most '.self::MAX_HTML_LENGTH.' characters.']);
        }
        $this->validateTextNodes($this->parseFragment($html)->documentElement);
        if (preg_match('/[^\s\p{Z}]/u', html_entity_decode(strip_tags($html), ENT_HTML5, 'UTF-8')) !== 1) {
            throw ValidationException::withMessages(['html' => 'Enter a message body.']);
        }

        return ['subject' => $message['subject'], 'html' => $html];
    }

    /** Browsers serialize textarea line breaks differently across form encodings. */
    public function canonicalHtml(string $html): string
    {
        return str_replace(["\r\n", "\r"], "\n", $html);
    }

    /** Replace tokens once using saved values. Only body replacements enter HTML. */
    public function personalize(string $subject, string $html, string $first, string $last, string $event): array
    {
        $values = array_combine(self::CODES, [$first, $last, $event]);

        return [
            'subject' => preg_replace_callback(self::TOKEN, fn ($match) => preg_replace('/\p{Cc}/u', ' ', $values[strtolower($match[1])] ?? $match[0]), $subject),
            'html' => preg_replace_callback(self::TOKEN, fn ($match) => e($values[strtolower($match[1])] ?? $match[0]), $html),
        ];
    }

    private function validateCodes(string $value, string $field): void
    {
        $remaining = preg_replace_callback(self::TOKEN, fn ($match) => in_array(strtolower($match[1]), self::CODES, true) ? '' : $match[0], $value);
        if (str_contains($remaining, '[[') || str_contains($remaining, ']]')) {
            throw ValidationException::withMessages([$field => 'Use only the listed short-codes with both pairs of brackets.']);
        }
    }

    private function parseFragment(string $html): DOMDocument
    {
        // HTML parsers repair broken nesting. Validate balanced editor markup first, normalizing HTML void tags and entities for XML.
        $html = preg_replace_callback('~<(br|hr|img|input|wbr|area|base|col|embed|link|meta|param|source|track)\b((?:"[^"]*"|\x27[^\x27]*\x27|[^>\x27"])*)>~i',
            fn ($match) => rtrim($match[0], '>').(str_ends_with(rtrim($match[2]), '/') ? '>' : '/>'), $html);
        $html = preg_replace_callback('/&([a-z][a-z0-9]+);/i', function ($match) {
            $decoded = html_entity_decode($match[0], ENT_HTML5, 'UTF-8');

            return $decoded === $match[0] ? $match[0] : mb_encode_numericentity($decoded, [0, 0x10FFFF, 0, 0xFFFFFF], 'UTF-8');
        }, $html);

        $document = new DOMDocument;
        if (! $document->loadXML('<?xml version="1.0" encoding="UTF-8"?><body>'.$html.'</body>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw ValidationException::withMessages(['html' => 'The message contains malformed HTML.']);
        }

        return $document;
    }

    private function validateTextNodes(DOMNode $node): void
    {
        if ($node->nodeType === XML_TEXT_NODE) {
            $this->validateCodes($node->nodeValue, 'html');
        } elseif ($node->nodeType !== XML_ELEMENT_NODE) {
            throw ValidationException::withMessages(['html' => 'Use only message text and formatting.']);
        }

        foreach ($node->attributes ?? [] as $attribute) {
            if (str_contains($attribute->value, '[[') || str_contains($attribute->value, ']]')) {
                throw ValidationException::withMessages(['html' => 'Short-codes can only appear in text, outside link destinations and formatting.']);
            }
        }

        foreach ($node->childNodes as $child) {
            $this->validateTextNodes($child);
        }
    }
}
