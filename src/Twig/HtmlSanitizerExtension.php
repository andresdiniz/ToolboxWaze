<?php

declare(strict_types=1);

namespace App\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * Filtro |sanitize_html: mantem so HTML basico e seguro (lista de permissao).
 * Remove scripts, iframes, eventos on*, javascript: e estilos perigosos.
 * Se algo falhar, devolve o texto escapado (nunca HTML cru).
 */
final class HtmlSanitizerExtension extends AbstractExtension
{
    private const TAGS = [
        'p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'small', 'mark', 'code', 'pre',
        'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'span', 'div', 'blockquote', 'hr',
        'a', 'img', 'sub', 'sup', 'table', 'thead', 'tbody', 'tr', 'th', 'td',
    ];

    private const REMOVER = [
        'script', 'style', 'iframe', 'object', 'embed', 'applet', 'form', 'input', 'button',
        'textarea', 'select', 'option', 'link', 'meta', 'base', 'svg', 'math', 'template',
        'noscript', 'frame', 'frameset', 'audio', 'video', 'source', 'canvas',
    ];

    private const ESTILOS = [
        'color', 'background-color', 'font-weight', 'font-style', 'font-size', 'text-align', 'text-decoration',
        'margin', 'margin-top', 'margin-bottom', 'margin-left', 'margin-right',
        'padding', 'padding-top', 'padding-bottom', 'padding-left', 'padding-right',
    ];

    public function getFilters(): array
    {
        return [new TwigFilter('sanitize_html', $this->sanitize(...), ['is_safe' => ['html']])];
    }

    public function sanitize(mixed $html): string
    {
        if (!is_scalar($html) && !($html instanceof \Stringable)) {
            return '';
        }
        $html = (string) $html;
        if (trim($html) === '') {
            return '';
        }

        try {
            $anterior = libxml_use_internal_errors(true);
            $doc = new \DOMDocument('1.0', 'UTF-8');
            $ok = $doc->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
            libxml_clear_errors();
            libxml_use_internal_errors($anterior);

            $raiz = $ok ? $doc->getElementsByTagName('div')->item(0) : null;
            if (!$raiz instanceof \DOMElement) {
                return $this->escapar($html);
            }

            $this->limpar($raiz);

            $saida = '';
            foreach ($raiz->childNodes as $filho) {
                $saida .= $doc->saveHTML($filho);
            }

            return $saida;
        } catch (\Throwable) {
            return $this->escapar($html);
        }
    }

    private function escapar(string $texto): string
    {
        return htmlspecialchars($texto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function limpar(\DOMNode $no): void
    {
        foreach (iterator_to_array($no->childNodes) as $filho) {
            if ($filho instanceof \DOMText) {
                continue;
            }
            if (!$filho instanceof \DOMElement) {
                $no->removeChild($filho);
                continue;
            }

            $tag = strtolower($filho->nodeName);
            if (in_array($tag, self::REMOVER, true)) {
                $no->removeChild($filho);
                continue;
            }

            $this->limpar($filho);

            if (!in_array($tag, self::TAGS, true)) {
                while ($filho->firstChild !== null) {
                    $no->insertBefore($filho->firstChild, $filho);
                }
                $no->removeChild($filho);
                continue;
            }

            $this->limparAtributos($filho, $tag);
        }
    }

    private function limparAtributos(\DOMElement $el, string $tag): void
    {
        foreach (iterator_to_array($el->attributes) as $attr) {
            $nome = strtolower($attr->nodeName);
            $valor = (string) $attr->nodeValue;
            $novo = null;

            if ($nome === 'class') {
                $limpo = trim((string) preg_replace('/[^A-Za-z0-9 _-]/', '', $valor));
                $novo = $limpo !== '' ? $limpo : null;
            } elseif ($nome === 'title') {
                $novo = mb_substr($valor, 0, 200);
            } elseif ($nome === 'style') {
                $limpo = $this->estiloSeguro($valor);
                $novo = $limpo !== '' ? $limpo : null;
            } elseif ($tag === 'a' && $nome === 'href') {
                $novo = $this->urlSegura($valor, true) ? trim($valor) : null;
            } elseif ($tag === 'a' && $nome === 'target') {
                $novo = $valor === '_blank' ? '_blank' : null;
            } elseif ($tag === 'img' && $nome === 'src') {
                $novo = $this->urlSegura($valor, false) ? trim($valor) : null;
            } elseif ($tag === 'img' && $nome === 'alt') {
                $novo = mb_substr($valor, 0, 200);
            } elseif ($tag === 'img' && in_array($nome, ['width', 'height'], true)) {
                $novo = (ctype_digit($valor) && (int) $valor <= 2000) ? $valor : null;
            } elseif (in_array($tag, ['td', 'th'], true) && in_array($nome, ['colspan', 'rowspan'], true)) {
                $novo = (ctype_digit($valor) && (int) $valor <= 20) ? $valor : null;
            }

            $el->removeAttribute($attr->nodeName);
            if ($novo !== null) {
                $el->setAttribute($nome, $novo);
            }
        }

        if ($tag === 'a' && $el->getAttribute('target') === '_blank') {
            $el->setAttribute('rel', 'noopener noreferrer');
        }
    }

    private function urlSegura(string $url, bool $permitirContato): bool
    {
        $v = (string) preg_replace('/[\x00-\x20\x7f]+/', '', $url);
        if ($v === '') {
            return false;
        }
        $padrao = $permitirContato
            ? '#^(https?:|mailto:|tel:|/(?!/)|\#)#i'
            : '#^(https?:|/(?!/))#i';

        return preg_match($padrao, $v) === 1;
    }

    private function estiloSeguro(string $css): string
    {
        $saida = [];
        foreach (explode(';', $css) as $decl) {
            $partes = explode(':', $decl, 2);
            if (count($partes) !== 2) {
                continue;
            }
            $prop = strtolower(trim($partes[0]));
            $val = trim($partes[1]);
            if (!in_array($prop, self::ESTILOS, true) || $val === '') {
                continue;
            }
            if (preg_match('/^[#A-Za-z0-9%., ()\-]+$/', $val) !== 1 || stripos($val, 'url') !== false || stripos($val, 'expression') !== false) {
                continue;
            }
            $saida[] = $prop . ':' . $val;
        }

        return implode(';', $saida);
    }
}
