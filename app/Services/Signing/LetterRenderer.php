<?php

declare(strict_types=1);

namespace App\Services\Signing;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRStringText;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * KEJ-001: renders an official letter (Blade → dompdf). The QR code is drawn as a table so the server needs no
 * image extension. Draft previews carry a watermark and no verification link.
 */
final class LetterRenderer
{
    public function html(string $templateKey, array $content, ?string $code, bool $draft): string
    {
        $url = $code === null ? null : self::verifyUrl($code);

        return view('letters.'.$templateKey, [
            'letter' => $content, 'draft' => $draft, 'code' => $code === null ? null : VerificationCode::format($code),
            'verifyUrl' => $url, 'qr' => $url === null ? null : $this->qrMatrix($url),
            'crest' => 'data:image/svg+xml;base64,'.base64_encode((string) file_get_contents(public_path('img/mbsp-logo.svg'))),
            'legalFooter' => (bool) config('signing.legal_footer'),
        ])->render();
    }

    /** PDF bytes. */
    public function render(string $templateKey, array $content, ?string $code, bool $draft): string
    {
        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');
        $options->setChroot([public_path()]);
        $pdf = new Dompdf($options);
        $pdf->setPaper('A4');
        $pdf->loadHtml($this->html($templateKey, $content, $code, $draft), 'UTF-8');
        $pdf->addInfo('Title', $draft ? 'Draf surat (bukan rasmi)' : (string) ($content['reference_no'] ?? 'Surat'));
        $pdf->addInfo('Creator', 'iNDECS, Majlis Bandaraya Seberang Perai');
        $pdf->render();

        return (string) $pdf->output();
    }

    public static function verifyUrl(string $code): string
    {
        return rtrim((string) config('signing.verify_base_url'), '/').'/sahkan/'.$code;
    }

    public static function templateVersion(string $templateKey): int
    {
        return preg_match('/-v(\d+)$/', $templateKey, $m) ? (int) $m[1] : 1;
    }

    /**
     * The QR module grid (true = dark), read from the library's text output: getQRMatrix() returns module
     * type flags, not darkness, so it cannot be used directly.
     *
     * @return list<list<bool>>
     */
    public static function qrModules(string $data): array
    {
        $text = (new QRCode(new QROptions(['eccLevel' => EccLevel::M, 'outputInterface' => QRStringText::class,
            'addQuietzone' => false, 'eol' => '
', 'outputBase64' => false])))->render($data);

        return array_map(function (string $line): array {
            $chars = mb_str_split($line);

            return array_values(array_map(fn (int $i): bool => $chars[$i] !== '░', range(0, count($chars) - 1, 2)));
        }, array_values(array_filter(explode('
', (string) $text), fn (string $l): bool => $l !== '')));
    }

    /** QR as an SVG data URI of plain black rects on the white page (dompdf's SVG renderer mishandles paths and fills). */
    private function qrMatrix(string $data): string
    {
        $grid = self::qrModules($data);
        $size = count($grid) + 8;
        $cells = '';
        foreach ($grid as $y => $row) {
            foreach ($row as $x => $dark) {
                if ($dark) {
                    $cells .= '<rect x="'.($x + 4).'" y="'.($y + 4).'" width="1" height="1"/>';
                }
            }
        }
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$size.' '.$size.'" width="'.$size.'" height="'.$size.'">'.$cells.'</svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
