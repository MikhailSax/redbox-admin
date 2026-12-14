<?php

namespace App\Service;

use App\Entity\MediaPlan;
use App\Entity\MediaPlanItem;
use Dompdf\Dompdf;
use Dompdf\Options;
use Psr\Log\LoggerInterface;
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
        private readonly LoggerInterface $logger,
        #[Autowire('%app.uploads_dir%')]
        private readonly string $uploadsDir,
        #[Autowire('%kernel.project_dir%/public/images/brand/logo-180.png')]
        private readonly string $logoPath,
    ) {
    }

    public function render(MediaPlan $plan): string
    {
        // a long plan with big photos takes a while on a shared hosting; maps have their own budget
        @set_time_limit(120);

        $photos = [];
        foreach ($plan->getItems() as $item) {
            $photos[$item->getId()] = $this->photoFor($item);
        }
        $maps = $this->mapsFor($plan);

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
     * "Медиаплан — Кафе «Лето».pdf": the download name. A title is free text ("Щиты 1/2"),
     * but a file name may not have slashes (HeaderUtils::makeDisposition() throws) or control characters.
     */
    public function filename(MediaPlan $plan): string
    {
        $title = trim((string) preg_replace(['~[/\\\\]+~u', '~[\\x00-\\x1F\\x7F]+~u', '~\\s{2,}~u'], ['-', ' ', ' '], (string) $plan->getTitle()), ' -');

        return 'Медиаплан'.('' !== $title ? ' — '.$title : '').'.pdf';
    }

    /**
     * "Mediaplan-Kafe-Leto.pdf": ASCII fallback for the download name.
     */
    public function asciiFilename(MediaPlan $plan): string
    {
        return 'Mediaplan-'.$this->slugger->slug((string) $plan->getTitle())->truncate(60).'.pdf';
    }

    /**
     * Piece of the map with a pin on each structure, as JPEG data URIs by item id
     * (null without coordinates or when the map service did not answer in time).
     *
     * @return array<int, string|null>
     */
    private function mapsFor(MediaPlan $plan): array
    {
        $maps = $points = [];
        foreach ($plan->getItems() as $item) {
            $maps[$item->getId()] = null;
            $product = $item->getProduct();
            if (null !== $product?->getLatitude() && null !== $product->getLongitude()) {
                $points[$item->getId()] = [(float) $product->getLatitude(), (float) $product->getLongitude()];
            }
        }

        try {
            $jpegs = $this->staticMap->jpegs(
                $points,
                (int) round(self::MAP_WIDTH * self::MAP_PX_PER_MM),
                (int) round(self::MAP_HEIGHT * self::MAP_PX_PER_MM),
            );
        } catch (\Throwable $e) {
            // the proposal is still worth having without maps
            $this->logger->error('Maps of the media plan PDF failed: {message}', ['message' => $e->getMessage(), 'exception' => $e]);
            $jpegs = [];
        }
        foreach ($jpegs as $id => $jpeg) {
            $maps[$id] = null === $jpeg ? null : 'data:image/jpeg;base64,'.base64_encode($jpeg);
        }

        return $maps;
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
        unset($data);
        if (false === $image) {
            return null;
        }

        // ~370 dpi in the frame is plenty for print; a portrait photo is limited by its height
        $fit = min(1, self::PHOTO_WIDTH / imagesx($image), self::PHOTO_WIDTH * self::FRAME_HEIGHT / self::FRAME_WIDTH / imagesy($image));
        if ($fit < 1) {
            $image = imagescale($image, max(1, (int) round(imagesx($image) * $fit)), max(1, (int) round(imagesy($image) * $fit))) ?: $image;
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
