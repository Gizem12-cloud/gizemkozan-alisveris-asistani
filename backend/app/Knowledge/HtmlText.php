<?php

namespace App\Knowledge;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;

// Mimari revizyon 5 (2026-11-24): bilgi sayfasının HTML'inden başlık + ana metin. Temaya özgü sınıf adına güvenilmez
// (genellenebilirlik): içerik blokları (p, li, td, dd, blockquote; ≥ 25 karakter, bağlantı oranı < %50) bulunur, bu
// blokların metninin en az %80'ini kapsayan EN DERİN öğe ana içerik sayılır (menüler, alt bilgi dışarıda kalır).
// script / style / nav / header / footer / aside / form ve diyaloglar (role=dialog, aria-modal, id / sınıfında cookie, consent,
// cerez, modal, popup — çerez onayı penceresi içeriğe karışıyordu) önce atılır. Sayfada <main> varsa arama onun içinde.
final class HtmlText
{
    private const DROP = ['script', 'style', 'noscript', 'svg', 'nav', 'header', 'footer', 'aside', 'form', 'iframe', 'button', 'select', 'template'];

    private const BLOCKS = ['p', 'li', 'td', 'dd', 'blockquote'];

    private const HEADINGS = ['h1', 'h2', 'h3', 'h4', 'h5'];

    private const MIN_BLOCK = 25;

    /** @return array{title: string, text: string} */
    public static function extract(string $html): array
    {
        $document = new DOMDocument;
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        $xpath = new DOMXPath($document);

        $title = self::clean($xpath->query('//h1')->item(0)?->textContent ?? '');
        if ($title === '') {
            $title = self::clean(preg_split('/\s[-|–]\s/u', $xpath->query('//title')->item(0)?->textContent ?? '')[0] ?? '');
        }

        foreach (self::DROP as $tag) {
            foreach (iterator_to_array($document->getElementsByTagName($tag)) as $node) {
                $node->parentNode?->removeChild($node);
            }
        }
        $dialogs = '//*[@role="dialog" or @aria-modal="true" or contains(translate(concat(@id, " ", @class), "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "cookie")'
            .' or contains(translate(concat(@id, " ", @class), "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "consent")'
            .' or contains(translate(concat(@id, " ", @class), "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "cerez")'
            .' or contains(translate(concat(@id, " ", @class), "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "modal")'
            .' or contains(translate(concat(@id, " ", @class), "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "popup")]';
        foreach (iterator_to_array($xpath->query($dialogs)) as $node) {
            $node->parentNode?->removeChild($node);
        }

        $scope = $xpath->query('//main')->item(0) ?? $document->getElementsByTagName('body')->item(0) ?? $document;
        $blocks = [];
        foreach ($xpath->query('.//'.implode(' | .//', self::BLOCKS), $scope) as $element) {
            /** @var DOMElement $element */
            $text = self::clean($element->textContent);
            if (mb_strlen($text) >= self::MIN_BLOCK && self::linkRatio($element, $text) < 0.5 && ! self::containsBlock($element)) {
                $blocks[] = [$element, mb_strlen($text)];
            }
        }

        if ($blocks === []) {
            return ['title' => $title, 'text' => self::clean($scope->textContent ?? '')];
        }

        $root = self::contentRoot($blocks);

        return ['title' => $title, 'text' => self::lines($root)];
    }

    /** @param list<array{DOMElement, int}> $blocks */
    private static function contentRoot(array $blocks): DOMNode
    {
        $total = array_sum(array_column($blocks, 1));
        $scores = [];
        $nodes = [];
        $depths = [];

        foreach ($blocks as [$element, $length]) {
            $depth = 0;
            for ($node = $element; $node !== null && $node instanceof DOMElement; $node = $node->parentNode) {
                $depth++;
            }
            for ($node = $element, $level = $depth; $node instanceof DOMElement; $node = $node->parentNode, $level--) {
                $id = spl_object_id($node);
                $scores[$id] = ($scores[$id] ?? 0) + $length;
                $nodes[$id] = $node;
                $depths[$id] = $level;
            }
        }

        $best = null;
        foreach ($scores as $id => $score) {
            if ($score >= 0.8 * $total && ($best === null || $depths[$id] > $depths[$best])) {
                $best = $id;
            }
        }

        return $nodes[$best];
    }

    // Kök altındaki bloklar ve başlıklar, belge sırasıyla, her biri bir satır.
    private static function lines(DOMNode $root): string
    {
        $lines = [];
        // Kökün kendisi de bir blok olabilir (tek paragraflı sayfa).
        $visit = function (DOMNode $node) use (&$visit, &$lines): void {
            if (! $node instanceof DOMElement) {
                return;
            }
            $tag = strtolower($node->tagName);
            if (in_array($tag, self::HEADINGS, true) || (in_array($tag, self::BLOCKS, true) && ! self::containsBlock($node))) {
                $text = self::clean($node->textContent);
                if ($text !== '' && ($lines === [] || end($lines) !== $text)) {
                    $lines[] = $text;
                }

                return;
            }
            foreach ($node->childNodes as $child) {
                $visit($child);
            }
        };
        $visit($root);

        return implode("\n", $lines);
    }

    private static function containsBlock(DOMElement $element): bool
    {
        foreach (self::BLOCKS as $tag) {
            if ($element->getElementsByTagName($tag)->length > 0) {
                return true;
            }
        }

        return false;
    }

    private static function linkRatio(DOMElement $element, string $text): float
    {
        $linked = 0;
        foreach ($element->getElementsByTagName('a') as $link) {
            $linked += mb_strlen(self::clean($link->textContent));
        }

        return $text === '' ? 1.0 : $linked / mb_strlen($text);
    }

    private static function clean(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
    }
}
