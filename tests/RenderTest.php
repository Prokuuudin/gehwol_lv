<?php
// tests/RenderTest.php — public pages from a temporary data folder and the built templates.
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../php/includes/render.php';

final class RenderTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        if (!is_file(TEMPLATE_DIR . '/_shell.html')) {
            $this->markTestSkipped('php/templates not built (run npx gulp build:docs)');
        }
        $this->dir = sys_get_temp_dir() . '/render_test_' . uniqid();
        mkdir($this->dir);
        putenv('GEHWOL_DATA_DIR=' . $this->dir);
        putenv('GEHWOL_PUBLIC_DIR=' . realpath(__DIR__ . '/../docs'));

        copy(__DIR__ . '/../php/data/categories.json', $this->dir . '/categories.json');
        $product = fn(int $id, bool $published, array $extra = []) => $extra + [
            'id' => $id, 'category_id' => 2, 'name' => "Produkts {$id}", 'subtitle' => 'Apakšvirsraksts',
            'description' => '<p>Apraksts</p>', 'active_ingredients' => '', 'images' => [], 'sort_order' => $id,
            'published' => $published, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-02-03 10:00:00',
        ];
        save_collection('products', [
            $product(1, true),
            $product(2, false),
            $product(3, true, ['name' => 'Ļauns <script>alert(1)</script>', 'description' => '<p onclick="x()">A</p><script>alert(2)</script>']),
        ]);
        $text = fn(int $id, string $title, bool $published, ?string $date = null) => [
            'id' => $id, 'title' => $title, 'date' => $date, 'text' => '<p>Teksts</p>', 'image' => null,
            'sort_order' => $id, 'published' => $published, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00',
        ];
        save_collection('news', [
            $text(1, 'Vecs jaunums', true, '2026-01-10'),
            $text(2, 'Jauns jaunums', true, '2026-05-01'),
            $text(3, 'Melnraksta jaunums', false, '2026-06-01'),
        ]);
        save_collection('articles', [$text(1, 'Raksts viens', true), $text(2, 'Raksta melnraksts', false)]);
    }

    protected function tearDown(): void
    {
        putenv('GEHWOL_DATA_DIR');
        if (isset($this->dir)) {
            array_map('unlink', glob($this->dir . '/*.*') ?: []);
            array_map('unlink', glob($this->dir . '/backups/*') ?: []);
            @rmdir($this->dir . '/backups');
            rmdir($this->dir);
        }
    }

    public function test_published_product_page(): void
    {
        [$status, , $html] = site_response('/produkts-1.html');
        $this->assertSame(200, $status);
        $this->assertMatchesRegularExpression('~href="\./css/main\.css\?v=\d+"~', $html);
        $this->assertStringContainsString('<h1 class="category__title">Produkts 1</h1>', $html);
        $this->assertStringContainsString('<link rel="canonical" href="https://gehwol.lv/produkts-1.html">', $html);
        $this->assertStringContainsString('href="gehwol-classic.html" class="category__crumb"', $html);
        $this->assertStringNotContainsString('<x-slot', $html);
    }

    public function test_draft_and_unknown_items_are_404(): void
    {
        foreach (['/produkts-2.html', '/produkts-999.html', '/jaunums-3.html', '/raksts-2.html', '/nav-tadas.html', '/produkts-01.html'] as $path) {
            [$status, , $html] = site_response($path);
            $this->assertSame(404, $status, $path);
            $this->assertStringContainsString('<meta name="robots" content="noindex">', $html, $path);
        }
    }

    public function test_admin_preview_renders_drafts(): void
    {
        $this->assertNull(render_product(2));
        $this->assertStringContainsString('<h1 class="category__title">Produkts 2</h1>', render_product(2, true));
        $this->assertStringContainsString('Melnraksta jaunums', render_text_page('news', 3, true));
        $this->assertNull(render_product(999, true));
    }

    public function test_user_content_is_escaped_and_sanitized(): void
    {
        [, , $html] = site_response('/produkts-3.html');
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringNotContainsString('onclick', $html);
        $this->assertStringContainsString('Ļauns &lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function test_category_lists_only_published_products(): void
    {
        [$status, , $html] = site_response('/gehwol-classic.html');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('href="produkts-1.html"', $html);
        $this->assertStringNotContainsString('href="produkts-2.html"', $html);
    }

    public function test_empty_category_shows_message(): void
    {
        [, , $html] = site_response('/gehwol-med.html');
        $this->assertStringContainsString('Šajā kategorijā vēl nav produktu.', $html);
    }

    public function test_home_shows_published_news_newest_first(): void
    {
        [$status, , $html] = site_response('/');
        $this->assertSame(200, $status);
        $this->assertLessThan(strpos($html, 'Vecs jaunums'), strpos($html, 'Jauns jaunums'));
        $this->assertStringNotContainsString('Melnraksta jaunums', $html);
        $this->assertStringContainsString('href="raksts-1.html"', $html);
        $this->assertStringNotContainsString('Raksta melnraksts', $html);
        $cardStart = strpos($html, 'href="jaunums-2.html"');
        $titlePosition = strpos($html, 'class="news__slide-title"', $cardStart);
        $imagePosition = strpos($html, 'class="news__image"', $cardStart);
        $this->assertNotFalse($titlePosition);
        $this->assertNotFalse($imagePosition);
        $this->assertTrue($titlePosition < $imagePosition, 'news title must appear before its image');
    }

    public function test_index_html_permanently_redirects_to_canonical_homepage(): void
    {
        [$status, , $body, $headers] = site_response('/index.html');

        $this->assertSame(301, $status);
        $this->assertSame('', $body);
        $this->assertSame('/', $headers['Location']);
    }

    public function test_home_shows_multiple_published_videos_in_manual_order(): void
    {
        $video = fn(int $id, string $title, int $order, bool $published) => [
            'id' => $id,
            'title' => $title,
            'video' => "uploads/videos/" . str_repeat((string)$id, 32) . '.mp4',
            'poster' => null,
            'sort_order' => $order,
            'published' => $published,
        ];
        save_collection('videos', [
            $video(1, 'Otrais video', 20, true),
            $video(2, 'Pirmais video', 10, true),
            $video(3, 'Melnraksta video', 5, false),
        ]);

        [, , $html] = site_response('/');

        $this->assertSame(2, substr_count($html, 'class="video__card"'));
        $this->assertLessThan(strpos($html, 'Otrais video'), strpos($html, 'Pirmais video'));
        $this->assertStringNotContainsString('Melnraksta video', $html);
        $this->assertStringContainsString('src="./uploads/videos/' . str_repeat('2', 32) . '.mp4"', $html);
    }

    public function test_home_hides_video_section_when_no_video_is_published(): void
    {
        save_collection('videos', []);
        [, , $html] = site_response('/');
        $this->assertStringNotContainsString('<section class="video"', $html);
        $this->assertStringNotContainsString('<x-slot name="videos"', $html);
    }

    public function test_video_initializer_seeds_legacy_install_once_without_restoring_deleted_rows(): void
    {
        $this->assertFileDoesNotExist($this->dir . '/videos.json');
        initialize_videos();
        $this->assertCount(1, load_collection('videos'));

        save_collection('videos', []);
        initialize_videos();
        $this->assertSame([], load_collection('videos'));
    }

    public function test_news_page_shows_date(): void
    {
        [, , $html] = site_response('/jaunums-2.html');
        $this->assertStringContainsString('<p class="content-detail__meta">01.05.2026</p>', $html);
        $this->assertStringContainsString('<meta property="og:type" content="article">', $html);
        $this->assertStringContainsString('<meta name="description" content="Jauns jaunums — Teksts">', $html);
        $this->assertStringContainsString('<meta name="twitter:description" content="Jauns jaunums — Teksts">', $html);
    }

    public function test_news_and_articles_have_article_structured_data(): void
    {
        [, , $html] = site_response('/jaunums-2.html');
        preg_match('~<script type="application/ld\+json">(.*?)</script>~s', $html, $m);
        $types = array_column(json_decode($m[1], true)['@graph'], null, '@type');
        $this->assertSame('Jauns jaunums', $types['Article']['headline']);
        $this->assertSame('2026-05-01', $types['Article']['datePublished']);
        $this->assertSame('2026-05-01', $types['Article']['dateModified'], 'never before the publication date');
        $this->assertStringContainsString('<meta property="article:published_time" content="2026-05-01">', $html);
        $this->assertStringContainsString('<meta property="article:modified_time" content="2026-05-01">', $html);

        [, , $product] = site_response('/produkts-1.html');
        $this->assertStringNotContainsString('"Article"', $product);
    }

    public function test_article_shows_selected_published_products_in_order(): void
    {
        $articles = load_collection('articles');
        $articles[0]['products'] = [3, 2, 1, 99];
        $articles[0]['products_title'] = 'Ieteicamie produkti';
        save_collection('articles', $articles);

        [, , $html] = site_response('/raksts-1.html');
        $this->assertStringContainsString('<h2>Ieteicamie produkti</h2><div class="category__grid">', $html);
        $this->assertStringContainsString('<h3 class="product-card__title">Produkts 1</h3>', $html);
        $this->assertLessThan(strpos($html, 'href="produkts-1.html"'), strpos($html, 'href="produkts-3.html"'));
        $this->assertStringNotContainsString('produkts-2.html', $html, 'drafts are skipped');
        $this->assertStringNotContainsString('produkts-99.html', $html, 'missing products are skipped');
    }

    public function test_article_without_products_has_no_product_grid(): void
    {
        [, , $html] = site_response('/raksts-1.html');
        $this->assertStringNotContainsString('category__grid', $html);
    }

    public function test_old_article_urls_redirect_to_normalized_ids(): void
    {
        $articles = load_collection('articles');
        foreach ($articles as &$article) {
            if ((int) $article['id'] === 2) {
                $article['published'] = true;
            }
        }
        unset($article);
        foreach ([6, 7] as $legacyId) {
            $articles[] = [
                'id' => $legacyId,
                'title' => 'Vecā adrese migrācijas laikā',
                'text' => '<p>Saturs</p>',
                'image' => null,
                'sort_order' => $legacyId,
                'published' => true,
                'created_at' => '2026-01-01 00:00:00',
                'updated_at' => '2026-01-01 00:00:00',
            ];
        }
        save_collection('articles', $articles, $this->dir);

        [$firstStatus, , , $firstHeaders] = site_response('/raksts-6.html');
        [$secondStatus, , , $secondHeaders] = site_response('/raksts-7.html');

        $this->assertSame(301, $firstStatus);
        $this->assertSame('/raksts-1.html', $firstHeaders['Location']);
        $this->assertSame(301, $secondStatus);
        $this->assertSame('/raksts-2.html', $secondHeaders['Location']);
    }

    public function test_sitemap_lists_published_content_only(): void
    {
        [$status, $type, $xml] = site_response('/sitemap.xml');
        $this->assertSame(200, $status);
        $this->assertStringStartsWith('application/xml', $type);
        $this->assertStringContainsString('<loc>https://gehwol.lv/produkts-1.html</loc><lastmod>2026-02-03</lastmod>', $xml);
        $this->assertStringContainsString('<loc>https://gehwol.lv/rekviziti.html</loc>', $xml);
        $this->assertSame(1, substr_count($xml, '<loc>https://gehwol.lv/gehwol-classic.html</loc>'));
        $this->assertStringNotContainsString('_shell.html', $xml);
        $this->assertStringNotContainsString('produkts-2.html', $xml);
        $this->assertStringNotContainsString('jaunums-3.html', $xml);
        $this->assertNotFalse(simplexml_load_string($xml));
    }

    public function test_pages_show_built_in_partners_until_the_admin_saves_a_list(): void
    {
        foreach (['/', '/produkts-1.html', '/gehwol-classic.html', '/rekviziti.html', '/nav-tadas.html'] as $path) {
            [, , $html] = site_response($path);
            $this->assertStringContainsString('href="https://www.benu.lv/zimoli/gehwol"', $html, $path);
            $this->assertStringContainsString('src="./img/partners/hairshop.jpeg"', $html, $path);
            $this->assertStringContainsString('href="' . e(HEALTHSTORE_PRODUCTS_URL) . '"', $html, $path);
            $this->assertStringContainsString('src="./' . HEALTHSTORE_LOGO_PATH . '"', $html, $path);
            $this->assertStringContainsString('<small>GEHWOL ražotājs</small>', $html, $path);
            $this->assertStringContainsString('class="partners__card partners__card--manufacturer"', $html, $path);
            $this->assertStringContainsString('<use href="./img/svgsprite/sprite.symbol.svg#logo"></use>', $html, $path);
            $this->assertStringNotContainsString('<x-slot', $html, $path);
        }
    }

    public function test_legal_pages_are_rendered_from_templates(): void
    {
        [$status, , $html] = site_response('/rekviziti.html');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('<link rel="canonical" href="https://gehwol.lv/rekviziti.html">', $html);
        [$status] = site_response('/_shell.html');
        $this->assertSame(404, $status);
    }

    public function test_saved_partners_replace_the_built_in_list(): void
    {
        $logo = 'uploads/partners/' . str_repeat('a', 32) . '.png';
        save_collection('partners', [
            ['group' => 'retailer', 'name' => 'Aptieka <b>', 'subtitle' => '', 'url' => 'https://aptieka.example.lv/?a=1&b=2', 'logo' => $logo],
        ]);
        [, , $html] = site_response('/');
        $this->assertStringContainsString('href="https://aptieka.example.lv/?a=1&amp;b=2"', $html);
        $this->assertStringContainsString('class="partners__link partners__link--logo"', $html);
        $this->assertStringContainsString('src="./' . $logo . '"', $html);
        $this->assertStringContainsString('alt="Aptieka &lt;b&gt;"', $html);
        $this->assertStringNotContainsString('benu.lv', $html);
        $this->assertStringNotContainsString('GEHWOL ražotājs</h2>', $html, 'empty group is hidden');

        save_collection('partners', []);
        [, , $html] = site_response('/');
        $this->assertStringNotContainsString('class="partners"', $html);
    }

    public function test_older_hairshop_row_gets_the_built_in_logo(): void
    {
        $logo = partner_logo([
            'name' => 'Hairshop',
            'url' => 'https://www.hairshop.lv/lv/gehwol',
        ]);

        $this->assertSame(['src' => 'img/partners/hairshop.jpeg', 'alt' => 'Hairshop'], $logo);
    }

    public function test_old_healthstore_asset_path_is_replaced_with_the_cache_busted_path(): void
    {
        $logo = partner_logo([
            'name' => 'Healthstore.lv',
            'url' => 'https://healthstore.lv/',
            'logo' => 'img/partners/Healthstore1.png',
        ]);

        $this->assertSame(['src' => HEALTHSTORE_LOGO_PATH, 'alt' => 'Healthstore.lv'], $logo);
    }

    public function test_legacy_saved_partner_list_gets_new_healthstore_card_only_until_next_save(): void
    {
        $legacy = [
            ['group' => 'retailer', 'name' => 'Vecais tirgotājs', 'subtitle' => '', 'url' => 'https://vecais.lv/'],
        ];
        save_collection('partners', $legacy);
        [, , $html] = site_response('/');
        $this->assertStringContainsString('href="' . e(HEALTHSTORE_PRODUCTS_URL) . '"', $html);
        $this->assertStringContainsString('src="./' . HEALTHSTORE_LOGO_PATH . '"', $html);

        save_collection('partners', [
            ['group' => 'retailer', 'name' => 'Healthstore.lv', 'subtitle' => '', 'url' => 'https://healthstore.lv/'],
        ]);
        [, , $html] = site_response('/');
        $this->assertStringContainsString('href="' . e(HEALTHSTORE_PRODUCTS_URL) . '"', $html);

        save_collection('partners', [
            ['group' => 'retailer', 'name' => 'Vecais tirgotājs', 'subtitle' => '', 'url' => 'https://vecais.lv/', 'logo' => ''],
        ]);
        [, , $html] = site_response('/');
        $this->assertStringNotContainsString('healthstore.lv', $html);
    }

    public function test_partner_form_rows(): void
    {
        [$rows, $errors] = partners_from_form([
            ['sort_order' => '2', 'group' => 'retailer', 'name' => ' B ', 'subtitle' => '', 'url' => 'https://b.lv/', 'logo' => 'uploads/partners/' . str_repeat('b', 32) . '.png'],
            ['sort_order' => '1', 'group' => 'manufacturer', 'name' => 'A', 'subtitle' => 'Ražotājs', 'url' => 'https://a.de/', 'logo' => 'img/partners/a.png', 'logo_remove' => '1'],
            ['sort_order' => '3', 'group' => 'retailer', 'name' => 'C', 'subtitle' => '', 'url' => 'https://c.lv/', 'remove' => '1'],
            ['sort_order' => '4', 'group' => 'hacker', 'name' => '', 'subtitle' => '', 'url' => ''],
        ]);
        $this->assertSame([], $errors);
        $this->assertSame(['A', 'B'], array_column($rows, 'name'));
        $this->assertSame(['manufacturer', 'retailer'], array_column($rows, 'group'));
        $this->assertSame(['', 'uploads/partners/' . str_repeat('b', 32) . '.png'], array_column($rows, 'logo'));

        [, $errors] = partners_from_form([
            ['group' => 'retailer', 'name' => '', 'url' => 'https://x.lv/'],
            ['group' => 'retailer', 'name' => 'X', 'url' => 'javascript:alert(1)'],
            ['group' => 'retailer', 'name' => 'Y', 'url' => 'www.y.lv'],
            ['group' => 'retailer', 'name' => 'Z', 'url' => 'https://z.lv/', 'logo' => '../php/data/products.json'],
        ]);
        $this->assertCount(4, $errors);
    }

    public function test_missing_slot_is_an_error(): void
    {
        $this->expectException(RuntimeException::class);
        fill_slot('<p></p>', 'main', 'x');
    }
}
