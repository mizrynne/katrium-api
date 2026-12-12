<?php

namespace App\Services;

use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\File;

class StatementPdfRenderer
{
    /** Renders a frozen breakdown to PDF bytes. Never touches live data, never makes a network request. */
    public function render(array $breakdown): string
    {
        $html = view('statements.pdf', ['b' => $breakdown, 'logo' => $this->logo()])->render();

        $dompdf = new Dompdf($this->options());

        try {
            $dompdf->loadHtml($html, 'UTF-8');
            $dompdf->setPaper(config('statements.paper', 'A4'));
            $dompdf->render();

            return (string) $dompdf->output();
        } finally {
            // Dompdf's frame tree is full of reference cycles: without this a batch of 100 renders keeps growing.
            unset($dompdf, $html);
            gc_collect_cycles();
        }
    }

    public function options(): Options
    {
        $cache = storage_path('framework/dompdf');
        File::ensureDirectoryExists($cache, 0775);

        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('isJavascriptEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isFontSubsettingEnabled', true);
        $options->set('defaultFont', 'DejaVu Sans');   // core fonts have no peso sign
        $options->set('dpi', 96);
        $options->set('fontCache', $cache);            // generated metrics and font files: never inside vendor/
        $options->set('tempDir', $cache);
        $options->set('logOutputFile', $cache.'/log.htm');
        $options->set('chroot', [resource_path('statements')]);
        $options->set('allowedProtocols', ['data://' => ['rules' => []], 'file://' => ['rules' => []]]);

        return $options;
    }

    private function logo(): ?string
    {
        static $cache = [];

        $path = config('statements.logo');

        if (! $path || ! is_file($path)) {
            return null;
        }

        return $cache[$path] ??= 'data:'.(str_ends_with(strtolower($path), '.jpg') ? 'image/jpeg' : 'image/png')
            .';base64,'.base64_encode((string) file_get_contents($path));
    }
}