<?php

declare(strict_types=1);
namespace App\Service;

use App\Entity\Package;
use League\CommonMark\CommonMarkConverter;

/** Uses cached evidence only: opening a package page never triggers network requests. */
final class PackageResources
{
    /** @return list<array{kind:string,label:string,url:string,source:string}> */
    public function forPackage(Package $package): array
    {
        $links = [];
        $this->add($links, $package->canonicalProbe['homepageUrl'] ?? null, 'website', 'GitHub Website');
        $this->add($links, $package->data['support']['docs'] ?? null, 'docs', 'Composer documentation');
        $this->add($links, $package->data['homepage'] ?? null, 'website', 'Composer homepage');

        if (trim($package->readme ?? '') !== '') {
            // Parse Markdown reference links and HTML anchors; DOM parsing never fetches linked URLs.
            $html = (string) (new CommonMarkConverter(['html_input' => 'allow', 'allow_unsafe_links' => false]))->convert($package->readme);
            $dom = new \DOMDocument();
            $previous = libxml_use_internal_errors(true);
            try { $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING); }
            finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
            $xpath = new \DOMXPath($dom);
            foreach ($xpath->query('//a[@href and not(ancestor::pre) and not(ancestor::code)]') as $anchor) {
                if (!$anchor instanceof \DOMElement) {
                    continue;
                }
                $url = $anchor->getAttribute('href');
                $label = trim($anchor->textContent.' '.$anchor->getAttribute('title'));
                foreach ($anchor->getElementsByTagName('img') as $image) { $label .= ' '.$image->getAttribute('alt'); }
                $kind = $this->classify($url, $label);
                if ($kind !== null) { $this->add($links, $url, $kind, 'README'); }
            }
            // RST and plain README links to Read the Docs are useful even without Markdown syntax.
            $plainText = implode("\n", array_map(static fn (\DOMNode $node): string => $node->textContent, iterator_to_array($xpath->query('//text()[not(ancestor::pre) and not(ancestor::code)]'))));
            preg_match_all('~https?://[a-z0-9.-]+\.readthedocs\.(?:io|org)(?:/[^\s<>"\)\]]*)?~i', $plainText, $matches);
            foreach ($matches[0] as $url) { $this->add($links, rtrim($url, '.,;'), 'docs', 'README'); }
        }
        $order = ['demo' => 0, 'docs' => 1, 'website' => 2];
        uasort($links, static fn (array $a, array $b): int => $order[$a['kind']] <=> $order[$b['kind']]);
        return array_slice(array_values($links), 0, 8);
    }

    private function classify(string $url, string $label): ?string
    {
        $host = strtolower(parse_url($url, PHP_URL_HOST) ?: '');
        if (preg_match('/\b(demo|playground|sandbox|live preview|try online|try it|showcase)\b/i', $label)) { return 'demo'; }
        if (preg_match('/(^|\.)readthedocs\.(io|org)$/', $host)
            || preg_match('/\b(documentation|docs|manual|user guide)\b/i', $label)) { return 'docs'; }
        if (preg_match('/\b(project website|official website|homepage)\b/i', $label)) { return 'website'; }
        return null;
    }

    private function add(array &$links, mixed $url, string $kind, string $source): void
    {
        if (!is_string($url) || $url === '') { return; }
        $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5));
        $parts = parse_url($url);
        if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || preg_match('/[\x00-\x20\x7f]/', $url)) { return; }
        $host = strtolower($parts['host']);
        // A source repository is not a live demo. Its link is already shown separately.
        if (in_array($host, ['github.com','www.github.com','gitlab.com','bitbucket.org','packagist.org'], true)
            && !($kind === 'docs' && preg_match('~/(wiki|blob|tree)/~', $parts['path'] ?? ''))) { return; }
        $kind = $this->classify($url, '') ?? $kind;
        $key = $host.':'.($parts['port'] ?? '').rtrim($parts['path'] ?? '', '/').'?'.($parts['query'] ?? '');
        if ($kind === 'docs' && preg_match('/(^|\.)readthedocs\.(io|org)$/', $host)) { $key = $host.':docs'; }
        $priority = ['demo' => 0, 'docs' => 1, 'website' => 2];
        if (isset($links[$key]) && $priority[$links[$key]['kind']] <= $priority[$kind]) { return; }
        $links[$key] = ['kind' => $kind, 'label' => match ($kind) {'demo'=>'Live demo', 'docs'=>'Documentation', default=>'Project website'}, 'url'=>$url, 'source'=>$source];
    }
}
