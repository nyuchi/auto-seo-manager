<?php
/**
 * Update the plugin from GitHub Releases.
 *
 * A plugin distributed outside wordpress.org gets no update notice, so sites
 * silently sit on whatever version was installed. This wires the release feed
 * into WordPress's own update machinery: the admin shows "update available"
 * and the one-click update works exactly as it does for a directory plugin.
 *
 * The hooks are registered on every request, not only in wp-admin, because
 * WordPress checks for updates from wp-cron, from automatic background
 * updates, over REST and from WP-CLI as well.
 *
 * Deliberately self-contained rather than vendoring an update library. The
 * whole mechanism is one API call and two filters, and keeping it visible
 * means the auth path for a private repository is auditable.
 *
 * For a private repository define a fine-grained token with Contents: read:
 *
 *     define( 'AUTO_SEO_GITHUB_TOKEN', 'github_pat_...' );
 *
 * in wp-config.php. Without it, a private repo simply reports no updates
 * rather than failing loudly on every admin page load.
 *
 * @package AutoSEOManager
 */

if (!defined('ABSPATH')) {
    exit;
}

class AutoSEOUpdater {

    const REPO        = 'nyuchi/auto-seo-manager';
    const RENAMED_REPO = 'nyuchi/wordpress-optimization';
    const REPO_ID     = 988383875;
    const CACHE_KEY  = 'auto_seo_release_check';
    const CACHE_TTL  = 6 * HOUR_IN_SECONDS;

    /** @var string plugin_basename() of the main file */
    protected $basename;

    /** @var string current version */
    protected $version;

    public function __construct($file) {
        $this->basename = plugin_basename($file);
        $this->version  = AUTO_SEO_VERSION;

        add_filter('pre_set_site_transient_update_plugins', array($this, 'inject_update'));
        add_filter('plugins_api', array($this, 'plugin_details'), 10, 3);
        add_filter('http_request_args', array($this, 'authorise_download'), 10, 2);

        // WordPress follows redirects itself and re-sends every header to the
        // new location. GitHub answers an asset download with a redirect to
        // its storage host, which must not receive the token.
        add_action('requests-requests.before_redirect', array($this, 'drop_token_on_redirect'), 10, 2);

        // Let an admin force a fresh check rather than waiting out the cache.
        add_action('admin_init', array($this, 'maybe_flush'));
    }

    protected function repo() {
        return apply_filters('auto_seo_updater_repo', self::REPO);
    }

    /**
     * The WordPress package keeps its legacy basename. The official release
     * feed uses the repository's stable GitHub ID, independent of its name.
     * A configured third-party feed continues to use its own repository path.
     */
    protected function release_endpoint() {
        $repo = $this->repo();

        if (self::REPO === $repo || self::RENAMED_REPO === $repo) {
            return 'https://api.github.com/repositories/' . self::REPO_ID . '/releases/latest';
        }

        return 'https://api.github.com/repos/' . $repo . '/releases/latest';
    }

    protected function token() {
        $token = defined('AUTO_SEO_GITHUB_TOKEN') ? AUTO_SEO_GITHUB_TOKEN : '';

        return apply_filters('auto_seo_updater_token', $token);
    }

    /**
     * The newest release, or null.
     *
     * Cached hard: this runs on the update-check cycle, and an uncached call
     * would hit the API on every admin page for every site.
     *
     * @return array|null
     */
    protected function latest_release() {
        $cached = get_site_transient(self::CACHE_KEY);

        if (is_array($cached)) {
            return $cached ? $cached : null;
        }

        $args = array(
            'timeout' => 10,
            'headers' => array(
                'Accept'     => 'application/vnd.github+json',
                'User-Agent' => 'nyuchi-wordpress-optimization/' . $this->version,
            ),
        );

        $token = $this->token();

        if ($token) {
            $args['headers']['Authorization'] = 'Bearer ' . $token;
        }

        $response = wp_remote_get(
            $this->release_endpoint(),
            $args
        );

        if (is_wp_error($response) || 200 !== (int) wp_remote_retrieve_response_code($response)) {
            // Cache the failure briefly too. A private repo with no token, or a
            // rate limit, would otherwise retry on every single page load.
            set_site_transient(self::CACHE_KEY, array(), 30 * MINUTE_IN_SECONDS);

            return null;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);

        if (!is_array($body) || empty($body['tag_name'])) {
            set_site_transient(self::CACHE_KEY, array(), 30 * MINUTE_IN_SECONDS);

            return null;
        }

        $release = array(
            'version'   => ltrim((string) $body['tag_name'], 'vV'),
            'url'       => isset($body['html_url']) ? $body['html_url'] : '',
            'notes'     => isset($body['body']) ? (string) $body['body'] : '',
            'published' => isset($body['published_at']) ? $body['published_at'] : '',
            'package'   => '',
        );

        // Prefer the built zip asset. The auto-generated source tarball has the
        // wrong folder name inside it, which installs the plugin to a directory
        // WordPress will not recognise as an update of this one.
        if (!empty($body['assets']) && is_array($body['assets'])) {
            foreach ($body['assets'] as $asset) {
                if (!empty($asset['browser_download_url']) && isset($asset['name']) && substr((string) $asset['name'], -4) === '.zip') {
                    $release['package'] = $asset['browser_download_url'];
                    $release['api_url'] = isset($asset['url']) ? $asset['url'] : '';
                    break;
                }
            }
        }

        set_site_transient(self::CACHE_KEY, $release, self::CACHE_TTL);

        return $release;
    }

    /**
     * Add ourselves to WordPress's update list when a newer release exists.
     */
    public function inject_update($transient) {
        if (!is_object($transient)) {
            return $transient;
        }

        $release = $this->latest_release();

        if (!$release || empty($release['package'])) {
            return $transient;
        }

        if (version_compare($release['version'], $this->version, '<=')) {
            return $transient;
        }

        $item = (object) array(
            'id'            => $this->repo(),
            'slug'          => dirname($this->basename),
            'plugin'        => $this->basename,
            'new_version'   => $release['version'],
            'url'           => $release['url'],
            'package'       => $this->token() && !empty($release['api_url']) ? $release['api_url'] : $release['package'],
            'tested'        => '',
            'requires_php'  => '8.2',
        );

        if (!isset($transient->response) || !is_array($transient->response)) {
            $transient->response = array();
        }

        $transient->response[$this->basename] = $item;

        return $transient;
    }

    /**
     * Populate the "View details" modal.
     */
    public function plugin_details($result, $action, $args) {
        if ('plugin_information' !== $action) {
            return $result;
        }

        if (empty($args->slug) || $args->slug !== dirname($this->basename)) {
            return $result;
        }

        $release = $this->latest_release();

        if (!$release) {
            return $result;
        }

        return (object) array(
            'name'          => 'Nyuchi WordPress Optimization',
            'slug'          => dirname($this->basename),
            'version'       => $release['version'],
            'author'        => '<a href="https://www.nyuchi.com">Nyuchi Web Services</a>',
            'homepage'      => $release['url'],
            'requires_php'  => '8.2',
            'last_updated'  => $release['published'],
            'sections'      => array(
                'description' => 'SEO, metadata, and database cleaning and editing for WordPress. Automates Yoast SEO fields, reports what is costing the database, repairs attachments whose file and record disagree, and exposes the lot to the REST API and to MCP clients.',
                'changelog'   => $release['notes'] ? wpautop(wp_kses_post($release['notes'])) : 'See the release notes on GitHub.',
            ),
            'download_link' => $release['package'],
        );
    }

    /**
     * A private repository's asset needs an auth header and an octet-stream
     * Accept, otherwise GitHub returns the JSON metadata instead of the file
     * and WordPress unzips nothing.
     */
    public function authorise_download($args, $url) {
        $token = $this->token();

        if (!$token || !$this->is_repo_api_url($url)) {
            return $args;
        }

        if (!isset($args['headers']) || !is_array($args['headers'])) {
            $args['headers'] = array();
        }

        $args['headers']['Authorization'] = 'Bearer ' . $token;
        $args['headers']['Accept']        = 'application/octet-stream';

        return $args;
    }

    /**
     * Whether $url is this repository's GitHub API over HTTPS.
     *
     * Parsed rather than substring-matched: any other host can carry
     * "api.github.com/repos/<repo>" in its path or query string, and plain
     * http would send the token in the clear.
     *
     * @param string $url Request URL.
     * @return bool
     */
    protected function is_repo_api_url($url) {
        $parts = wp_parse_url($url);

        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host']) || empty($parts['path'])) {
            return false;
        }

        if ('https' !== strtolower($parts['scheme']) || 'api.github.com' !== strtolower($parts['host'])) {
            return false;
        }

        if (isset($parts['port']) && 443 !== (int) $parts['port']) {
            return false;
        }

        $repo = $this->repo();
        if (self::REPO !== $repo && self::RENAMED_REPO !== $repo) {
            return 0 === strpos($parts['path'], '/repos/' . $repo . '/');
        }

        // The official feed can return named asset URLs on either side of
        // the rename. Keep authorization narrowly scoped to release assets.
        foreach (array('/repos/' . self::REPO, '/repos/' . self::RENAMED_REPO, '/repositories/' . self::REPO_ID) as $prefix) {
            if (1 === preg_match('~^' . preg_quote($prefix, '~') . '/releases/assets/[0-9]+$~D', $parts['path'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Remove our token from a request being redirected off api.github.com.
     *
     * Hooked to Requests' before_redirect, which passes the location and the
     * headers by reference. Other Authorization headers are left alone.
     *
     * @param string $location Redirect target.
     * @param array  $headers  Headers about to be re-sent.
     */
    public function drop_token_on_redirect(&$location, &$headers) {
        if (!is_array($headers) || $this->is_repo_api_url($location)) {
            return;
        }

        $token = $this->token();

        if (!$token) {
            return;
        }

        foreach ($headers as $name => $value) {
            if ('authorization' === strtolower((string) $name) && 'Bearer ' . $token === $value) {
                unset($headers[$name]);
            }
        }
    }

    /**
     * ?auto-seo-check-updates=1 on any admin page clears the cache.
     */
    public function maybe_flush() {
        if (empty($_GET['auto-seo-check-updates']) || !current_user_can('update_plugins')) {
            return;
        }

        delete_site_transient(self::CACHE_KEY);
        delete_site_transient('update_plugins');
    }
}
