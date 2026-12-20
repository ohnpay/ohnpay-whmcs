<?php

declare(strict_types=1);

namespace OhnPay\Whmcs;

/** An HTTP answer of the callback file, apart from sending it, so tests can read it. */
final class Response
{
    public int $status;

    public string $body;

    public ?string $location;

    private string $type;

    private function __construct(int $status, string $body, ?string $location, string $type = 'text/html; charset=utf-8')
    {
        $this->status = $status;
        $this->body = $body;
        $this->location = $location;
        $this->type = $type;
    }

    /** 303: the browser follows with a GET, also after a form. */
    public static function redirect(string $url): self
    {
        return new self(303, '', $url);
    }

    /** @param array<string, string> $values */
    public static function json(array $values): self
    {
        return new self(200, (string) json_encode($values), null, 'application/json');
    }

    public static function text(int $status, string $text): self
    {
        return new self($status, $text, null);
    }

    /** A small page with one message and a way back to the invoice. */
    public static function page(int $status, string $message, string $backUrl): self
    {
        return new self($status, '<!doctype html><html lang="' . Text::htmlLang() . '"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">'
            . '<title>OhnPay</title><style>body{max-width:32rem;margin:15vh auto;padding:0 1.5rem;font:1.1rem/1.6 system-ui,sans-serif;color:#222}</style>'
            . '</head><body><p>' . Text::escape($message) . '</p><p><a href="' . Text::escape($backUrl) . '">'
            . Text::escape(Text::get('back_to_invoice')) . '</a></p></body></html>', null);
    }

    public function send(): void
    {
        http_response_code($this->status);
        header('Content-Type: ' . $this->type);
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        if ($this->location !== null) {
            header('Location: ' . $this->location);
        }

        echo $this->body;
    }
}
