<?php
/**
 * Plugin Name:  Pure OG Mopro
 * Plugin URI:   https://github.com/martinorgla/pure-og-mopro
 * Description:  Lightweight Open Graph meta tags — no bloat, no ads, one database read per request.
 * Version:      1.1.0
 * Author:       Mopro OÜ / Martin Orgla
 * License:      GPL-2.0-or-later
 * Text Domain:  pure-og-mopro
 * Requires PHP: 8.0
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Pure_OG_Mopro
{
    private static ?self $instance = null;
    private ?array $cache = null;

    public const  OPT = 'pure_og_mopro';
    private const VERSION = '1.1.0';
    private const SETTINGS_PAGE = 'pure-og-mopro';
    private const SETTINGS_GROUP = 'pure_og_mopro_group';
    private const SECTION_GENERAL = 'general';
    private const SECTION_SOCIAL = 'social';
    private const DESC_MIN = 50;
    private const DESC_MAX = 500;
    private const DESC_DEFAULT = 300;
    private const PREVIEW_SIZE = [120, 63];
    private const HEAD_PRIORITY = 5;
    private const OG_PREFIX = 'og: https://ogp.me/ns# article: https://ogp.me/ns/article#';
    private const FB_PREFIX = ' fb: https://ogp.me/ns/fb#';
    private const TYPE_ARTICLE = 'article';
    private const TYPE_WEBSITE = 'website';
    private const TWITTER_CARD = 'summary_large_image';

    public static function get_instance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
        add_filter('language_attributes', [$this, 'add_og_prefix']);
        add_action('wp_head', [$this, 'output_tags'], self::HEAD_PRIORITY);
        add_action('admin_menu', [$this, 'add_settings_page']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
    }

    // -------------------------------------------------------------------------
    // Settings — single get_option(), cached for the lifetime of the request
    // -------------------------------------------------------------------------

    private function s(): array
    {
        return $this->cache ??= wp_parse_args(
                (array)get_option(self::OPT, []),
                [
                        'default_image_id' => 0,
                        'default_image_url' => '',
                        'twitter_site' => '',
                        'fb_app_id' => '',
                        'description_length' => self::DESC_DEFAULT,
                ]
        );
    }

    // -------------------------------------------------------------------------
    // Front-end output
    // -------------------------------------------------------------------------

    public function add_og_prefix(string $output): string
    {
        $prefix = self::OG_PREFIX;

        if ($this->s()['fb_app_id']) {
            $prefix .= self::FB_PREFIX;
        }

        return $output . ' prefix="' . $prefix . '"';
    }

    public function output_tags(): void
    {
        if (is_singular()) {
            global $post;

            if ($post) {
                $this->output_for_post($post);
            }
        } elseif (is_home()) {
            $this->output_for_home();
        }
    }

    private function output_for_post(WP_Post $post): void
    {
        $max_len = max(self::DESC_MIN, min(self::DESC_MAX, (int)$this->s()['description_length']));
        $is_article = !is_page() && !is_front_page();

        $raw = wp_strip_all_tags(get_the_excerpt($post));

        if (!$raw) {
            $raw = wp_strip_all_tags($post->post_content);
        }

        $title = get_the_title($post->ID);
        $description = mb_substr($raw, 0, $max_len, 'UTF-8');
        $url = (string)get_permalink($post->ID);
        $type = $is_article ? self::TYPE_ARTICLE : self::TYPE_WEBSITE;

        $thumbnail_id = (int)get_post_thumbnail_id($post->ID);
        $img = $thumbnail_id ? $this->img_from_id($thumbnail_id) : $this->default_img();

        $this->print_og($type, $title, $description, $url, $img);

        if ($is_article) {
            $cats = get_the_category($post->ID);
            $section = $cats ? $cats[0]->name : '';
            $author_url = (string)get_author_posts_url((int)$post->post_author);

            $this->print_article(
                    (string)get_the_date('c', $post->ID),
                    (string)get_the_modified_date('c', $post->ID),
                    $author_url,
                    $section
            );
        }

        $this->print_twitter($title, $description, $img);
    }

    /**
     * Handles is_home(): the blog posts index, whether it is the front page
     * or a dedicated "Posts page" set in Settings > Reading.
     */
    private function output_for_home(): void
    {
        // When a "Posts page" is assigned and we're not on the main front page,
        // use that page's own title/description instead of the site-wide defaults.
        $blog_page_id = is_front_page() ? 0 : (int)get_option('page_for_posts');
        $blog_page = $blog_page_id ? get_post($blog_page_id) : null;

        if ($blog_page instanceof WP_Post) {
            $max_len = max(self::DESC_MIN, min(self::DESC_MAX, (int)$this->s()['description_length']));
            $raw = wp_strip_all_tags(get_the_excerpt($blog_page));

            if (!$raw) {
                $raw = wp_strip_all_tags($blog_page->post_content);
            }

            $title = get_the_title($blog_page->ID);
            $description = mb_substr($raw, 0, $max_len, 'UTF-8');
            $url = (string)get_permalink($blog_page->ID);
        } else {
            $title = get_bloginfo('name');
            $description = get_bloginfo('description');
            $url = home_url('/');
        }

        $img = $this->default_img();

        $this->print_og(self::TYPE_WEBSITE, $title, $description, $url, $img);
        $this->print_twitter($title, $description, $img);
    }

    // -------------------------------------------------------------------------
    // Image helpers
    // -------------------------------------------------------------------------

    private function img_from_id(int $id): array
    {
        $meta = (array)wp_get_attachment_metadata($id);

        return [
                'url' => (string)wp_get_attachment_url($id),
                'width' => (int)($meta['width'] ?? 0),
                'height' => (int)($meta['height'] ?? 0),
                'alt' => (string)get_post_meta($id, '_wp_attachment_image_alt', true),
                'mime' => (string)get_post_mime_type($id),
        ];
    }

    private function default_img(): array
    {
        $s = $this->s();
        $id = (int)$s['default_image_id'];

        if ($id) {
            return $this->img_from_id($id);
        }

        if ($s['default_image_url']) {
            return [
                    'url' => $s['default_image_url'],
                    'width' => 0,
                    'height' => 0,
                    'alt' => '',
                    'mime' => $this->mime_from_url($s['default_image_url']),
            ];
        }

        return [];
    }

    private function mime_from_url(string $url): string
    {
        $ext = strtolower(pathinfo((string)parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));

        return match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            default => '',
        };
    }

    // -------------------------------------------------------------------------
    // Tag printers
    // -------------------------------------------------------------------------

    private function print_og(string $type, string $title, string $description, string $url, array $img): void
    {
        $s = $this->s();

        echo "\n";
        echo "<!-- This site uses the Pure OG Mopro plugin -->\n";
        printf('<meta property="og:type" content="%s">' . "\n", esc_attr($type));
        printf('<meta property="og:site_name" content="%s">' . "\n", esc_attr(get_bloginfo('name')));
        printf('<meta property="og:locale" content="%s">' . "\n", esc_attr(get_locale()));
        printf('<meta property="og:title" content="%s">' . "\n", esc_attr($title));

        if ($description) {
            printf('<meta property="og:description" content="%s">' . "\n", esc_attr($description));
        }

        printf('<meta property="og:url" content="%s">' . "\n", esc_url($url));

        if (!empty($img['url'])) {
            printf('<meta property="og:image" content="%s">' . "\n", esc_url($img['url']));

            if ($img['width'] && $img['height']) {
                printf('<meta property="og:image:width" content="%d">' . "\n", $img['width']);
                printf('<meta property="og:image:height" content="%d">' . "\n", $img['height']);
            }

            if ($img['alt']) {
                printf('<meta property="og:image:alt" content="%s">' . "\n", esc_attr($img['alt']));
            }

            if ($img['mime']) {
                printf('<meta property="og:image:type" content="%s">' . "\n", esc_attr($img['mime']));
            }
        }

        if ($s['fb_app_id']) {
            printf('<meta property="fb:app_id" content="%s">' . "\n", esc_attr($s['fb_app_id']));
        }
    }

    private function print_article(string $published, string $modified, string $author_url, string $section): void
    {
        printf('<meta property="article:published_time" content="%s">' . "\n", esc_attr($published));
        printf('<meta property="article:modified_time" content="%s">' . "\n", esc_attr($modified));

        if ($author_url) {
            printf('<meta property="article:author" content="%s">' . "\n", esc_url($author_url));
        }

        if ($section) {
            printf('<meta property="article:section" content="%s">' . "\n", esc_attr($section));
        }
    }

    private function print_twitter(string $title, string $description, array $img): void
    {
        $s = $this->s();

        printf('<meta name="twitter:card" content="%s">' . "\n", self::TWITTER_CARD);

        if ($s['twitter_site']) {
            printf('<meta name="twitter:site" content="@%s">' . "\n", esc_attr($s['twitter_site']));
        }

        printf('<meta name="twitter:title" content="%s">' . "\n", esc_attr($title));

        if ($description) {
            printf('<meta name="twitter:description" content="%s">' . "\n", esc_attr($description));
        }

        if (!empty($img['url'])) {
            printf('<meta name="twitter:image" content="%s">' . "\n", esc_url($img['url']));

            if ($img['alt']) {
                printf('<meta name="twitter:image:alt" content="%s">' . "\n", esc_attr($img['alt']));
            }
        }
    }

    // -------------------------------------------------------------------------
    // Settings page
    // -------------------------------------------------------------------------

    public function add_settings_page(): void
    {
        add_options_page(
                __('Pure OG Mopro', 'pure-og-mopro'),
                __('Pure OG', 'pure-og-mopro'),
                'manage_options',
                self::SETTINGS_PAGE,
                [$this, 'render_settings_page']
        );
    }

    public function register_settings(): void
    {
        register_setting(self::SETTINGS_GROUP, self::OPT, [
                'sanitize_callback' => [$this, 'sanitize'],
        ]);

        add_settings_section(self::SECTION_GENERAL, __('General', 'pure-og-mopro'), '__return_false', self::SETTINGS_PAGE);

        add_settings_field('default_image', __('Default OG Image', 'pure-og-mopro'),
                [$this, 'field_image'], self::SETTINGS_PAGE, self::SECTION_GENERAL);

        add_settings_field('description_length', __('Description Length', 'pure-og-mopro'),
                [$this, 'field_description_length'], self::SETTINGS_PAGE, self::SECTION_GENERAL);

        add_settings_section(self::SECTION_SOCIAL, __('Social Networks', 'pure-og-mopro'), '__return_false', self::SETTINGS_PAGE);

        add_settings_field('twitter_site', __('X / Twitter Handle', 'pure-og-mopro'),
                [$this, 'field_twitter'], self::SETTINGS_PAGE, self::SECTION_SOCIAL);

        add_settings_field('fb_app_id', __('Facebook App ID', 'pure-og-mopro'),
                [$this, 'field_fb_app_id'], self::SETTINGS_PAGE, self::SECTION_SOCIAL);
    }

    public function sanitize(mixed $raw): array
    {
        if (!is_array($raw)) {
            $raw = [];
        }

        return [
                'default_image_id' => absint($raw['default_image_id'] ?? 0),
                'default_image_url' => esc_url_raw($raw['default_image_url'] ?? ''),
                'twitter_site' => sanitize_text_field(ltrim($raw['twitter_site'] ?? '', '@')),
                'fb_app_id' => sanitize_text_field($raw['fb_app_id'] ?? ''),
                'description_length' => max(self::DESC_MIN, min(self::DESC_MAX, absint($raw['description_length'] ?? self::DESC_DEFAULT))),
        ];
    }

    public function field_image(): void
    {
        $s = $this->s();
        $id = (int)$s['default_image_id'];

        if ($id) {
            $url = (string)wp_get_attachment_url($id);
        } else {
            $url = $s['default_image_url'];
        }
        ?>
        <div id="pure-og-wrap">
            <div id="pure-og-preview" <?php if (!$id) {
                echo 'style="display:none"';
            } ?>>
                <?php if ($id) {
                    echo wp_get_attachment_image($id, self::PREVIEW_SIZE);
                } ?>
            </div>
            <input type="hidden"
                   name="<?php echo esc_attr(self::OPT); ?>[default_image_id]"
                   id="pure-og-id"
                   value="<?php echo esc_attr($id); ?>">
            <input type="url"
                   name="<?php echo esc_attr(self::OPT); ?>[default_image_url]"
                   id="pure-og-url"
                   value="<?php echo esc_attr($url); ?>"
                   class="regular-text"
                   placeholder="https://">
            <p>
                <button type="button" class="button" id="pure-og-pick">
                    <?php esc_html_e('Select from Media Library', 'pure-og-mopro'); ?>
                </button>
                <button type="button" class="button" id="pure-og-clear"
                        <?php if (!$id) {
                            echo 'style="display:none"';
                        } ?>>
                    <?php esc_html_e('Remove', 'pure-og-mopro'); ?>
                </button>
            </p>
            <p class="description">
                <?php esc_html_e('Recommended: 1200×630 px, JPEG/PNG/WebP, under 1 MB. Used when a post has no featured image.', 'pure-og-mopro'); ?>
            </p>
        </div>
        <?php
    }

    public function field_description_length(): void
    {
        printf(
                '<input type="number" name="%s[description_length]" value="%d" min="%d" max="%d" step="10" class="small-text"><p class="description">%s</p>',
                esc_attr(self::OPT),
                (int)$this->s()['description_length'],
                self::DESC_MIN,
                self::DESC_MAX,
                esc_html__('Max characters for og:description (50–500). Default: 300.', 'pure-og-mopro')
        );
    }

    public function field_twitter(): void
    {
        printf(
                '<span style="line-height:2">@</span> <input type="text" name="%s[twitter_site]" value="%s" class="regular-text" placeholder="yourusername"><p class="description">%s</p>',
                esc_attr(self::OPT),
                esc_attr($this->s()['twitter_site']),
                esc_html__('X/Twitter handle without @. Adds twitter:site to every card.', 'pure-og-mopro')
        );
    }

    public function field_fb_app_id(): void
    {
        printf(
                '<input type="text" name="%s[fb_app_id]" value="%s" class="regular-text" placeholder="123456789012345"><p class="description">%s</p>',
                esc_attr(self::OPT),
                esc_attr($this->s()['fb_app_id']),
                esc_html__('Enables fb:app_id meta tag and Facebook Insights for your domain.', 'pure-og-mopro')
        );
    }

    public function render_settings_page(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Pure OG Mopro', 'pure-og-mopro'); ?></h1>
            <form method="post" action="options.php">
                <?php
                settings_fields(self::SETTINGS_GROUP);
                do_settings_sections(self::SETTINGS_PAGE);
                submit_button();
                ?>
            </form>
        </div>
        <?php
    }

    public function enqueue_assets(string $hook): void
    {
        if ('settings_page_' . self::SETTINGS_PAGE !== $hook) {
            return;
        }

        wp_enqueue_media();
        wp_enqueue_script(
                self::SETTINGS_PAGE . '-admin',
                plugins_url('admin.js', __FILE__),
                ['jquery'],
                self::VERSION,
                true
        );
    }
}

Pure_OG_Mopro::get_instance();
