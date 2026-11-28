<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Auth\Models\User;
use App\Domain\Content\Actions\AcceptPlanEntry;
use App\Domain\Content\Actions\AddContentFact;
use App\Domain\Content\Actions\ArchiveContent;
use App\Domain\Content\Actions\CreateContentItem;
use App\Domain\Content\Actions\MarkContentPublished;
use App\Domain\Content\Actions\MarkContentReady;
use App\Domain\Content\Actions\SaveContentRevision;
use App\Domain\Content\Actions\SaveTheme;
use App\Domain\Content\Actions\UpdateBrandProfile;
use App\Domain\Content\Hermes\Actions\IssueHermesToken;
use App\Domain\Content\Hermes\Actions\StartAgentRun;
use App\Domain\Content\Hermes\Actions\SubmitRevisionDraft;
use App\Domain\Content\Hermes\Actions\SubmitWeeklyPlan;
use App\Domain\Content\Hermes\Support\HermesDraftPolicy;
use App\Domain\Content\Models\ContentBrand;
use App\Domain\Content\Models\ContentItem;
use App\Domain\Content\Support\ContentPlan;
use App\Support\BusinessTime;
use Carbon\CarbonImmutable;
use Database\Seeders\Support\DemoImage;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * One week of Prasetya Webworks posts in every state (Draft, Ready, Published, Archived), built through the real
 * actions by one operator, demo (ADR-0012). Local and testing only; the copy is illustrative and states no real price
 * or promise.
 */
class ContentDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing', 'e2e')) {
            throw new RuntimeException('Demo content is for local and testing environments only.');
        }
        $brand = ContentBrand::query()->where('code', 'WEBWORKS')->first();
        $writer = User::query()->where('username', 'demo')->first();
        if ($brand === null || $writer === null || ContentItem::query()->exists()) {
            return;
        }

        // Illustrative rules for local and e2e only. Production gets no rules, themes, or facts until the owner
        // enters approved ones (ADR-0011, phase 2).
        app(UpdateBrandProfile::class)($brand, [
            'audience' => 'Pemilik UMKM yang baru mulai berjualan online. (Data contoh)',
            'voice' => 'Ramah, jelas, tanpa istilah teknis yang tidak perlu. (Data contoh)',
            'visual_guidance' => 'Latar polos warna brand, tipografi tebal, logo kecil di pojok bawah.',
            'preferred_terms' => ['website rapi', 'usaha Anda'],
            'forbidden_terms' => ['termurah', 'paling murah'],
            'forbidden_claims' => ['dijamin ranking 1'],
            'allowed_ctas' => ['Tanyakan kebutuhan Anda lewat DM'],
            'required_hashtags' => ['#prasetyawebworks'],
            'forbidden_hashtags' => [],
            'approved_examples' => [],
            'rejected_examples' => [],
            'caption_max_length' => 600,
            'hashtag_max' => 10,
            'topic_repeat_days' => 14,
        ], 'Data contoh untuk lokal dan e2e', $writer);
        $themes = [];
        foreach (['Edukasi', 'Portofolio', 'Promo'] as $name) {
            $themes[$name] = app(SaveTheme::class)($brand, null, $name, 'Data contoh', true, $writer);
        }
        app(AddContentFact::class)($brand, null, 'Contoh fakta: konsultasi awal gratis lewat DM.', 'Data contoh', null, $writer);

        $monday = CarbonImmutable::now(BusinessTime::zone())->startOfWeek(CarbonImmutable::MONDAY)->setTime(10, 0);
        $posts = [
            ['Kenapa website lambat merugikan bisnis', 0, 'published', [42, 157, 143], 'Edukasi'],
            ['3 tanda website Anda perlu diperbarui', 1, 'ready', [233, 196, 106], 'Edukasi'],
            ['Cerita klien: toko roti go online', 2, 'draft', [244, 162, 97], 'Portofolio'],
            ['Checklist sebelum meluncurkan website', 3, 'draft', [231, 111, 81], 'Edukasi'],
            ['Domain, hosting, dan SSL dalam satu menit', 4, 'draft', null, null],
            ['Tanya jawab: berapa lama membuat website?', 5, 'empty', null, null],
            ['Promo lama yang dibatalkan', 6, 'archived', null, null],
        ];

        foreach ($posts as [$title, $day, $state, $colour, $theme]) {
            $item = app(CreateContentItem::class)($brand, new ContentPlan($title, $monday->addDays($day)->utc(), $theme === null ? null : $themes[$theme]), $writer);
            if ($state === 'empty') {
                continue;
            }

            $image = $colour === null ? null : ['path' => DemoImage::file(1080, 1350, $colour), 'name' => 'demo.png'];
            $revision = app(SaveContentRevision::class)($item, (string) $item->activeRevision?->public_id, [
                'objective' => 'Edukasi pemilik usaha kecil tentang manfaat website yang cepat dan rapi.',
                'audience' => 'Pemilik UMKM yang baru mulai berjualan online.',
                'brief' => "Satu gambar 4:5 dengan judul besar \"{$title}\" dan satu poin utama.",
                'caption' => "{$title}.\n\nWebsite yang rapi membantu calon pelanggan percaya sebelum menghubungi Anda. Tanyakan kebutuhan Anda lewat DM.",
                'hashtags' => '#prasetyawebworks #websiteumkm #bisnisonline',
                'alt_text' => "Kartu berwarna dengan tulisan {$title}.",
                'visual_direction' => 'Latar polos warna brand, tipografi tebal, logo kecil di pojok bawah.',
            ], $image, $writer);
            if ($image !== null) {
                @unlink($image['path']);
            }
            if ($state === 'draft') {
                continue;
            }

            if ($state === 'archived') {
                app(ArchiveContent::class)($item, $revision->public_id, 'Kampanye dibatalkan (data contoh).', $writer);

                continue;
            }
            app(MarkContentReady::class)($item, $revision->public_id, $writer);
            if ($state === 'published') {
                app(MarkContentPublished::class)($item, $revision->public_id, CarbonImmutable::now(), null, 'Diposting manual dari akun Instagram brand.', $writer);
            }
        }

        // One Hermes proposal for next week, through the real Hermes actions (ADR-0019 §5), so Usulan Hermes has data.
        $token = app(IssueHermesToken::class)('hermes-demo', ['content:read', 'content:plan', 'content:draft'], $writer)['token'];
        $run = app(StartAgentRun::class)($token, $brand->code, 'Rencana minggu depan (data contoh)');
        $next = $monday->addWeek();
        app(SubmitWeeklyPlan::class)($run, $brand, $writer, $next, 'Edukasi kecepatan website (data contoh)', "Dua posting edukasi untuk pemilik UMKM.\nSatu ajakan konsultasi di akhir minggu.", [], [
            ['planned_at' => $next->addDay()->setTime(10, 0)->toIso8601String(), 'idea' => "Waktu muat dan pelanggan yang pergi\nBahas hubungan kecepatan website dengan penjualan.", 'theme' => array_key_first($themes), 'rationale' => 'Pertanyaan yang sering masuk lewat DM.'],
            ['planned_at' => $next->addDays(3)->setTime(10, 0)->toIso8601String(), 'idea' => 'Tiga cara cek kecepatan website sendiri', 'topic' => 'Kecepatan website'],
        ]);

        // A week later, an entry already accepted and drafted by Hermes (phase 3b), so the item page shows its notice.
        $later = $next->addWeek();
        $drafted = app(SubmitWeeklyPlan::class)($run, $brand, $writer, $later, 'Persiapan peluncuran (data contoh)', 'Satu posting checklist.', [], [
            ['planned_at' => $later->addDays(2)->setTime(10, 0)->toIso8601String(), 'idea' => "Checklist sebelum website diluncurkan\nDomain, SSL, kecepatan, dan formulir kontak."],
        ]);
        $item = app(AcceptPlanEntry::class)($drafted->entries()->sole(), $writer);
        app(SubmitRevisionDraft::class)($run, $brand, $writer, $item, HermesDraftPolicy::version($item->refresh()->activeRevision ?? throw new RuntimeException('No revision.')), [
            'objective' => 'Membantu pemilik usaha meluncurkan website tanpa lupa langkah penting.',
            'caption' => 'Sebelum website tayang, cek lima hal ini: domain, SSL, kecepatan, formulir kontak, dan tampilan di ponsel.',
            'hashtags' => '#websiteumkm #bisnisonline',
        ], 'Draf contoh.');
    }
}
