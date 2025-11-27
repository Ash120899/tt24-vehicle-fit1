<?php
namespace TT24_VF;

if (!defined('ABSPATH')) exit;

class Admin_Menu {
    public static function init() {
        add_action('admin_menu', [__CLASS__, 'register_menu'], 9);
        add_action('admin_init', [__CLASS__, 'legacy_redirects']);
        add_action('admin_menu', [__CLASS__, 'cleanup_old_menus'], 9999);
    }

    public static function register_menu() {
        if (!current_user_can('manage_options')) return;

        add_menu_page(
            'TT24 TecDoc tools',
            'TT24 TecDoc tools',
            'manage_options',
            'tt24-tools',
            [__CLASS__, 'render_tools_home'],
            'dashicons-car', // icono auto (no carrito)
            56
        );

        // Bloque Vehicle Fit
        add_submenu_page('tt24-tools', 'TT24 Vehicle Fit', 'TT24 Vehicle Fit', 'manage_options', 'tt24-vf-index', [__CLASS__, 'render_tools_home']);
        add_submenu_page('tt24-tools', 'VF · Importar',  '— VF · Importar', 'manage_options', 'tt24-vf-import',   [__CLASS__, 'render_vf_import']);
        add_submenu_page('tt24-tools', 'VF · Ajustes',   '— VF · Ajustes',  'manage_options', 'tt24-tec-settings', [__CLASS__, 'render_vf_settings']);

        // Bloque Sincronización
        add_submenu_page('tt24-tools', 'TT24 Sincronización', 'TT24 Sincronización', 'manage_options', 'tt24-sync-index',   [__CLASS__, 'render_sync_index']);
        add_submenu_page('tt24-tools', 'Sync · Registros',     '— Sync · Registros',   'manage_options', 'tt24-sync-logs',    [__CLASS__, 'render_sync_logs']);
        add_submenu_page('tt24-tools', 'Sync · Ajustes',       '— Sync · Ajustes',     'manage_options', 'tt24-sync-settings', [__CLASS__, 'render_sync_settings']);
        add_submenu_page('tt24-tools', 'Sync · WP-CLI',        '— Sync · WP-CLI',      'manage_options', 'tt24-sync-cli',      [__CLASS__, 'render_sync_cli']);
    }

    public static function render_tools_home() {
        if (!current_user_can('manage_options')) wp_die(__('No tienes permisos.', 'tt24-vehicle-fit'));
        echo '<div class="wrap"><h1>TT24 TecDoc tools</h1><p>Accede a Importar, Ajustes y Sincronización desde el menú.</p></div>';
    }

    public static function render_vf_import() {
        if (!current_user_can('manage_options')) wp_die(__('No tienes permisos.', 'tt24-vehicle-fit'));
        if (class_exists('\\TT24_VF\\Importer')) {
            if (method_exists('\\TT24_VF\\Importer', 'render_page')) {
                \TT24_VF\Importer::render_page();
            } elseif (method_exists('\\TT24_VF\\Importer', 'page')) {
                \TT24_VF\Importer::page();
            } else {
                echo '<div class="wrap"><h1>Importar</h1><p>No se encontró el método de render del importador (render_page() / page()).</p></div>';
            }
        } else {
            echo '<div class="wrap"><h1>Importar</h1><p>No se encontró la clase TT24_VF\Importer.</p></div>';
        }
    }

    public static function render_vf_settings() {
        if (!current_user_can('manage_options')) wp_die(__('No tienes permisos.', 'tt24-vehicle-fit'));
        if (class_exists('\\TT24_Settings') && method_exists('\\TT24_Settings','render')) {
            \TT24_Settings::render();
        } else {
            echo '<div class="wrap"><h1>Ajustes</h1><p>No se encontró TT24_Settings::render().</p></div>';
        }
    }

    public static function render_sync_index() {
        if (!current_user_can('manage_options')) wp_die(__('No tienes permisos.', 'tt24-vehicle-fit'));
        echo '<div class="wrap"><h1>TT24 Sincronización</h1><p>Revisa Registros, Ajustes y la guía WP-CLI.</p></div>';
    }

    public static function render_sync_logs() {
        if (!current_user_can('manage_options')) wp_die(__('No tienes permisos.', 'tt24-vehicle-fit'));
        if (class_exists('\\TT24_VF\\Sync_Log_CPT') && method_exists('\\TT24_VF\\Sync_Log_CPT','render_admin')) {
            \TT24_VF\Sync_Log_CPT::render_admin();
        } else {
            echo '<div class="wrap"><h1>Registros</h1><p>Abrir: <a href="' + admin_url('edit.php?post_type=tt24_sync_log') + '">CPT tt24_sync_log</a></p></div>';
        }
    }

    public static function render_sync_settings() {
        if (!current_user_can('manage_options')) wp_die(__('No tienes permisos.', 'tt24-vehicle-fit'));
        do_action('tt24_render_sync_settings');
        if (!has_action('tt24_render_sync_settings')) {
            echo '<div class="wrap"><h1>Ajustes de sincronización</h1><p>(Implementar UI aquí si procede)</p></div>';
        }
    }

    public static function render_sync_cli() {
        if (!current_user_can('manage_options')) wp_die(__('No tienes permisos.', 'tt24-vehicle-fit'));

        ?>
        <div id="tt24-cli-guide" class="wrap">
            <h1>WP-CLI: Quick Guide (TT24 OEM/IAM)</h1>
            <p class="subtitle">Operations &amp; debugging cheatsheet for monthly OEM/IAM sync, including optional Ref (safe-fill) updates.</p>

            <div class="tt24-grid">
                <nav class="tt24-toc" aria-label="Sections">
                    <h3>On this page</h3>
                    <ul>
                        <li><a href="#ssh">1) SSH connection</a></li>
                        <li><a href="#groups">2) TT24 command groups</a></li>
                        <li><a href="#single">3) Single product refresh</a></li>
                        <li><a href="#bulk">4) Bulk monthly refresh</a></li>
                        <li><a href="#cron">5) Run scheduled cron</a></li>
                        <li><a href="#options">6) Safe-fill options</a></li>
                        <li><a href="#logs">7) Logs &amp; diagnostics</a></li>
                        <li><a href="#meta">8) Metadata spot-checks</a></li>
                        <li><a href="#refs">9) Ref matching check</a></li>
                        <li><a href="#offset">10) Batch progress (offset)</a></li>
                        <li><a href="#force">11) Force run outside 21–23</a></li>
                        <li><a href="#changes">12) Change history</a></li>
                        <li><a href="#recap">Quick recap</a></li>
                    </ul>
                </nav>

                <main class="tt24-content">
                    <section id="ssh">
                        <h2>1) SSH connection</h2>
                        <p>Connect to your server and move to the WordPress install path.</p>
                        <div class="tt24-code">
                            <button class="copy" aria-label="Copy">Copy</button>
<pre><code># Example (replace USER/HOST/path)
ssh -p 65002 USER@HOST
cd ~/domains/your-domain.tld/public_html/your-site
pwd  # verify path
</code></pre>
                        </div>
                    </section>

                    <section id="groups">
                        <h2>2) TT24 command groups</h2>
                        <div class="tt24-code">
                            <button class="copy" aria-label="Copy">Copy</button>
<pre><code>wp help | grep -i tt24</code></pre>
                        </div>
                        <p>You should see groups like <code>tt24</code>, <code>tt24fa</code>, <code>tt24vf</code>. We use <strong>tt24 oemiam</strong>.</p>
                    </section>

                    <section id="single">
                        <h2>3) Single product refresh</h2>
                        <p>Refresh one product using TecAlliance data. Include Ref safe-fill with a limit.</p>
                        <div class="tt24-code">
                            <button class="copy" aria-label="Copy">Copy</button>
<pre><code># By ID
wp tt24 oemiam --id=42272 --fresh=true --mode=replace --include-refs=1 --limit=50

# By SKU
wp tt24 oemiam --sku=130895RED --fresh=true --mode=replace --include-refs=1 --limit=50
</code></pre>
                        </div>
                        <ul class="tt24-notes">
                            <li><code>--fresh=true</code>: force fresh data.</li>
                            <li><code>--mode=replace</code>: source-of-truth for OEM/IAM lists.</li>
                            <li><code>--include-refs=1</code>: enable Ref safe-fill.</li>
                            <li><code>--limit=50</code>: max Refs safe-filled per article (0 = unlimited).</li>
                        </ul>
                    </section>

                    <section id="bulk">
                        <h2>4) Bulk monthly refresh</h2>
                        <div class="tt24-code">
                            <button class="copy" aria-label="Copy">Copy</button>
<pre><code>wp tt24 oemiam --all --batch=300 --fresh=true --mode=replace --include-refs=1 --limit=50</code></pre>
                        </div>
                    </section>

                    <section id="cron">
                        <h2>5) Run the scheduled cron</h2>
                        <p>Monthly cron runs between the 21st–23rd; manual runs are allowed anytime.</p>
                        <div class="tt24-code">
                            <button class="copy" aria-label="Copy">Copy</button>
<pre><code>wp cron event list | grep -i vf
wp cron event run tt24_vf_oem_iam_cron
for i in {1..10}; do wp cron event run tt24_vf_oem_iam_cron; done</code></pre>
                        </div>
                    </section>

                    <section id="options">
                        <h2>6) Safe-fill options</h2>
                        <p>Ensure these keys exist in <code>tt24_vf_options</code>:</p>
                        <ul class="tt24-notes">
                            <li><code>safe_fill_limit</code> (integer; 0 = unlimited)</li>
                            <li><code>sync_safe_fill_refs</code> (0/1)</li>
                        </ul>
                        <div class="tt24-code">
                            <button class="copy" aria-label="Copy">Copy</button>
<pre><code>wp option get tt24_vf_options
wp option patch update tt24_vf_options safe_fill_limit 50
wp option patch update tt24_vf_options sync_safe_fill_refs 1</code></pre>
                        </div>
                    </section>

                    <section id="logs">
                        <h2>7) Logs &amp; diagnostics</h2>
                        <p><kbd>Ctrl</kbd> + <kbd>C</kbd> to exit <code>tail -f</code>.</p>
                        <div class="tt24-code">
                            <button class="copy" aria-label="Copy">Copy</button>
<pre><code>tail -f wp-content/debug.log | grep -i tt24
tail -n 200 wp-content/debug.log | grep -i tt24_sync_before_resolve -A 3
grep -i tt24_sync_ref_iter wp-content/debug.log | tail -n 50
grep -i "Synchronisierung abgeschlossen" wp-content/debug.log | tail -n 3</code></pre>
                        </div>
                    </section>

                    <section id="meta">
                        <h2>8) Metadata spot-checks</h2>
                        <div class="tt24-code">
                            <button class="copy" aria-label="Copy">Copy</button>
<pre><code>wp post meta get 42272 tt24_oem_list
wp post meta get 42272 tt24_oem_norm
wp post meta get 42272 tt24_iam_list
wp post meta get 42272 tt24_iam_norm</code></pre>
                        </div>
                    </section>

                    <section id="refs">
                        <h2>9) Ref matching (by ArticleNumber)</h2>
                        <div class="tt24-code">
                            <button class="copy" aria-label="Copy">Copy</button>
<pre><code>wp db query "
SELECT p.ID,
       MAX(CASE WHEN m.meta_key='_sku' THEN m.meta_value END) AS sku
FROM   wp_posts p
JOIN   wp_postmeta m ON m.post_id = p.ID
WHERE  p.post_type='product'
  AND  p.post_status IN ('publish','pending','draft')
  AND  EXISTS (
        SELECT 1 FROM wp_postmeta pm
        WHERE  pm.post_id=p.ID
          AND  pm.meta_key='tt24_article_number'
          AND  UPPER(TRIM(pm.meta_value))='130895RED'
      )
GROUP BY p.ID
ORDER BY p.ID;"</code></pre>
                        </div>
                    </section>

                    <section id="offset">
                        <h2>10) Batch progress (offset)</h2>
                        <div class="tt24-code">
                            <button class="copy" aria-label="Copy">Copy</button>
<pre><code>wp option get tt24_vf_oemiam_offset
wp option update tt24_vf_oemiam_offset 0</code></pre>
                        </div>
                    </section>

                    <section id="force">
                        <h2>11) Force run outside 21–23</h2>
                        <div class="tt24-code">
                            <button class="copy" aria-label="Copy">Copy</button>
<pre><code>wp eval "add_filter('tt24_vf_oem_iam_force_run','__return_true'); do_action('tt24_vf_oem_iam_cron');"</code></pre>
                        </div>
                    </section>

                    <section id="changes">
                        <h2>12) Change history</h2>
                        <div class="tt24-code">
                            <button class="copy" aria-label="Copy">Copy</button>
<pre><code>wp option get tt24_vf_oemiam_changes
wp option get tt24_vf_oemiam_changes --format=json | jq '.[:20]'
wp eval '
$all = get_option("tt24_vf_oemiam_changes", []);
$today = date("Y-m-d", current_time("timestamp"));
$out = array_values(array_filter($all, fn($e) => isset($e["time"]) && strpos($e["time"], $today) === 0));
echo json_encode(array_slice($out,0,50), JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE);
'
wp option delete tt24_vf_oemiam_changes
wp option delete tt24_vf_oemiam_last_updated</code></pre>
                        </div>
                    </section>

                    <section id="recap">
                        <h2>Quick recap</h2>
                        <div class="tt24-code">
                            <button class="copy" aria-label="Copy">Copy</button>
<pre><code># Single product (SKU + refs + limit)
wp tt24 oemiam --sku=YOURSKU --fresh=true --mode=replace --include-refs=1 --limit=50

# Cron once / multiple
wp cron event run tt24_vf_oem_iam_cron
for i in {1..10}; do wp cron event run tt24_vf_oem_iam_cron; done

# Offset controls
wp option get tt24_vf_oemiam_offset
wp option update tt24_vf_oemiam_offset 0

# Options
wp option get tt24_vf_options
wp option patch update tt24_vf_options safe_fill_limit 50
wp option patch update tt24_vf_options sync_safe_fill_refs 1

# Logs
tail -f wp-content/debug.log | grep -i tt24</code></pre>
                        </div>
                    </section>
                </main>
            </div>
        </div>
        <style>
        #tt24-cli-guide .subtitle{margin-top:8px;color:#666}
        #tt24-cli-guide .tt24-grid{display:grid;grid-template-columns:260px 1fr;gap:24px;margin-top:12px}
        #tt24-cli-guide .tt24-toc{background:#fff;border:1px solid #e5e7eb;border-radius:10px;padding:16px;position:sticky;top:80px}
        #tt24-cli-guide .tt24-toc h3{margin:0 0 8px 0}
        #tt24-cli-guide .tt24-toc ul{margin:0;padding-left:18px}
        #tt24-cli-guide .tt24-toc a{text-decoration:none}
        #tt24-cli-guide .tt24-content section{margin-bottom:26px}
        #tt24-cli-guide .tt24-code{position:relative}
        #tt24-cli-guide .tt24-code pre{background:#0f172a;color:#e5e7eb;border-radius:10px;padding:12px 14px;overflow:auto}
        #tt24-cli-guide .tt24-code .copy{position:absolute;top:8px;right:8px;border:1px solid #cbd5e1;background:#fff;border-radius:8px;padding:4px 10px;cursor:pointer}
        #tt24-cli-guide .tt24-notes{margin:10px 0 0 18px}
        @media (max-width: 1000px){
          #tt24-cli-guide .tt24-grid{grid-template-columns:1fr}
          #tt24-cli-guide .tt24-toc{position:relative;top:0}
        }
        </style>
        <script>
        (function(){
          const wrap=document.getElementById('tt24-cli-guide');
          if(!wrap) return;
          wrap.querySelectorAll('.tt24-code .copy').forEach(btn=>{
            btn.addEventListener('click', ()=>{
              const pre=btn.nextElementSibling;
              if(!pre) return;
              const text=pre.innerText;
              navigator.clipboard.writeText(text).then(()=>{
                const prev=btn.textContent; btn.textContent='Copied!';
                setTimeout(()=>btn.textContent=prev,1200);
              });
            });
          });
        })();
        </script>
        <?php
    }

    /** Redirecciones desde los slugs antiguos a los nuevos. */
    public static function legacy_redirects() {
        if (!is_admin() || !current_user_can('manage_options')) return;
        $map = [
            'tt24-vehicle-fit'          => 'tt24-vf-import',
            'tt24-vehicle-fit-settings' => 'tt24-tec-settings',
        ];
        if (!empty($_GET['page'])) {
            $p = sanitize_text_field($_GET['page']);
            if (isset($map[$p])) {
                wp_safe_redirect(admin_url('admin.php?page='.$map[$p]));
                exit;
            }
        }
    }

    /**
     * Limpia el menú duplicado “TT24 Vehicle Fit”.
     * 1) Por slugs típicos.
     * 2) Por título exacto "TT24 Vehicle Fit".
     */
    public static function cleanup_old_menus() {
        global $menu, $submenu;
        if (!is_array($menu)) return;

        $legacy_slugs = ['tt24-vehicle-fit','tt24-vf','tt24_vehicle_fit','tt24-vehicle-fit-main'];
        foreach ($menu as $idx => $item) {
            $slug  = isset($item[2]) ? $item[2] : '';
            $title = isset($item[0]) ? wp_strip_all_tags($item[0]) : '';
            if (in_array($slug, $legacy_slugs, true)) unset($menu[$idx]);
            if ($title === 'TT24 Vehicle Fit' && $slug !== 'tt24-tools') unset($menu[$idx]);
        }
        if (isset($submenu['tt24-vehicle-fit'])) unset($submenu['tt24-vehicle-fit']);
        if (isset($submenu['tt24-vf']))         unset($submenu['tt24-vf']);
    }
}
