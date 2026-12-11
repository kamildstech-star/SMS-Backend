<?php

namespace App\Domain\Fees;

use Dompdf\Dompdf;
use Dompdf\Options;

final class FeePdf
{
    /** Render only our fixed, escaped fee views. No external resources or scripts are accepted. */
    public function render(string $html): string
    {
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setAllowedProtocols(['file://']);
        $options->setChroot([base_path('vendor/dompdf/dompdf/lib/fonts')]);
        $options->setDefaultFont('DejaVu Sans');
        $options->setDefaultMediaType('print');
        $options->setIsFontSubsettingEnabled(true);
        $options->setTempDir(storage_path('framework/cache'));
        $options->setFontCache(storage_path('framework/cache'));

        $renderer = new Dompdf($options);
        $renderer->setPaper('A4', 'portrait');
        $renderer->loadHtml($html, 'UTF-8');
        $renderer->render();

        return $renderer->output();
    }
}
