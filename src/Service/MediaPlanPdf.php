<?php

namespace App\Service;

use App\Entity\MediaPlan;
use App\Entity\MediaPlanItem;
use Dompdf\Dompdf;
use Dompdf\Options;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\String\Slugger\SluggerInterface;
use Twig\Environment;

/**
 * Commercial proposal PDF for a client (dompdf; DejaVu Sans covers Cyrillic).
 */
class MediaPlanPdf
{
    private const PHOTO_WIDTH = 1400;
    // the photo frame on the page, mm: a photo is fitted inside it keeping its proportions
    private const FRAME_WIDTH = 96;
    private const FRAME_HEIGHT = 68;
    // the map beside the photo, mm, and its pixels per mm (the map service gives at most 650×450 px)
    private const MAP_WIDTH = 70;
    private const MAP_HEIGHT = 68;
    private const MAP_PX_PER_MM = 6.4;

    public function __construct(
        private readonly Environment $twig,
        private readonly SluggerInterface $slugger,
        private readonly StaticMap $staticMap,
        #[Autowire('%app.uploads_dir%')]
        private readonly string $uploadsDir,
        #[Autowire('%kernel.project_dir%/public/images/brand/logo-180.png')]
        private readonly string $logoPath,
    ) {
    }

    public function render(MediaPlan $plan): string
    {
        $photos = $maps = [];
        foreach ($plan->getItems() as $item) {
            $photos[$item->getId()] = $this->photoFor($item);
            $maps[$item->getId()] = $this->mapFor($item);
        }

        $html = $this->twig->render('admin/media_plan/pdf.html.twig', [
            'plan' => $plan,
            'photos' => $photos,
            'maps' => $maps,
            'logo' => is_file($this->logoPath) ? 'data:image/png;base64,'.base64_encode((string) file_get_contents($this->logoPath)) : null,
            'generatedAt' => new \DateTimeImmutable(),
        ]);

        $options = (new Options())
            ->setDefaultFont('DejaVu Sans')
            ->setIsRemoteEnabled(false); // everything is inline, never fetch URLs

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4');
        $dompdf->render();

        return (string) $dompdf->output();
    }

    /**
     * "Mediaplan-Kafe-Leto.pdf": ASCII fallback for the download name.
     */
    public function asciiFilename(MediaPlan $plan): string
    {
        return 'Mediaplan-'.$this->slugger->slug((string) $plan->getTitle())->truncate(60).'.pdf';
    }

    /**
     * Piece of the map with a pin on the structure, as a JPEG data URI; null without coordinates or a map.
     */
    private function mapFor(MediaPlanItem $item): ?string
    {
        $product = $item->getProduct();
        if (null === $product?->getLatitude() || null === $product->getLongitude()) {
            return null;
        }

        $jpeg = $this->staticMap->jpeg(
            (float) $product->getLatitude(),
            (float) $product->getLongitude(),
            (int) round(self::MAP_WIDTH * self::MAP_PX_PER_MM),
            (int) round(self::MAP_HEIGHT * self::MAP_PX_PER_MM),
        );

        return null === $jpeg ? null : 'data:image/jpeg;base64,'.base64_encode($jpeg);
    }

    /**
     * First photo of the side (or of the structure), downscaled and inlined as a JPEG data URI,
     * with its size in mm fitted into the frame without stretching.
     *
     * @return array{src: string, width: float, height: float, top: float, left: float}|null
     */
    private function photoFor(MediaPlanItem $item): ?array
    {
        $photo = $item->getSide()->getPhotos()->first() ?: $item->getProduct()?->getCoverPhoto();
        if (!$photo) {
            return null;
        }

        $path = $this->uploadsDir.'/'.$photo::UPLOAD_FOLDER.'/'.$photo->getFilename();
        $data = is_file($path) ? file_get_contents($path) : false;
        $image = false !== $data ? @imagecreatefromstring($data) : false;
        if (false === $image) {
            return null;
        }

        if (imagesx($image) > self::PHOTO_WIDTH) {
            $image = imagescale($image, self::PHOTO_WIDTH) ?: $image;
        }

        ob_start();
        imagejpeg($image, null, 85);
        $src = 'data:image/jpeg;base64,'.base64_encode((string) ob_get_clean());

        $scale = min(self::FRAME_WIDTH / imagesx($image), self::FRAME_HEIGHT / imagesy($image));
        $width = round(imagesx($image) * $scale, 2);
        $height = round(imagesy($image) * $scale, 2);

        return ['src' => $src, 'width' => $width, 'height' => $height, 'top' => round((self::FRAME_HEIGHT - $height) / 2, 2), 'left' => round((self::FRAME_WIDTH - $width) / 2, 2)];
    }
}
