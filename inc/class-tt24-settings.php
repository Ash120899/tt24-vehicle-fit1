<?php
/**
 * Ajustes TT24 Vehicle Fit
 * - Un solo campo Base URL (completa, con jsonEndpoint)
 * - Lieferant (Marke) ID y OEM/IAM‑Trennzeichen
 * - Migración automática desde legacy_endpoint -> base_url completo
 * - Defaults seguros
 * - Preferencias por defecto para el importador
 */
if ( ! class_exists( 'TT24_Settings' ) ) :

class TT24_Settings {
    const OPTION = 'tt24_vf_options';
    const LEGACY_OPTION = 'tt24_tec_options';

    /** Llama esto en admin_menu: add_action('admin_menu', ['TT24_Settings','menu']); */
    public static function menu() {
        add_options_page(
            'TT24 TecAlliance',
            'TT24 Vehicle Fit',
            'manage_options',
            'tt24-tec-settings',
            [ __CLASS__, 'render' ]
        );
        add_action( 'admin_init', [ __CLASS__, 'maybe_migrate_legacy' ] );
    }

    /** Valores por defecto */
    public static function defaults() {
        return [
            'api_key'   => '',
            'provider'  => 24891,
            'supplier_id' => 128, // <— NUEVO: configurable
            'market'    => 'DE',
            'lang'      => 'de',

            // URL COMPLETA al endpoint JSON (DLB)
            'base_url'  => 'https://webservice.tecalliance.services/pegasus-3-0/services/TecdocToCatDLB.jsonEndpoint',

            // NUEVO: separador OEM/IAM para el importador
            // valores permitidos: COMMA | LINE
            'oemiam_separator' => 'LINE',

            // Preferencias por defecto del importador
            'omit_pdfs_default'   => 1,
            'omit_images_default' => 0,
            'exact_match_default' => 1,
            'safe_fill_limit'     => 50,
            'sync_safe_fill_refs' => 0,

            // Opciones heredadas del sync/CLI
            'notify'   => '',
            'batch'    => 200,
            'logfile'  => '',
            'debug'    => 0,

            // versión de esquema de opciones
            '_ver' => 2,
        ];
    }

    private static function normalize_options_array( array $options ) {
        $options = is_array( $options ) ? $options : [];
        $options = self::migrate_legacy_keys( $options );

        $defaults = self::defaults();
        $options  = wp_parse_args( $options, $defaults );

        $options['api_key']     = (string) $options['api_key'];
        $options['provider']    = (int) $options['provider'];
        $options['supplier_id'] = (int) $options['supplier_id'];
        $options['market']      = strtoupper( substr( preg_replace( '/[^A-Z]/i', '', (string) $options['market'] ), 0, 2 ) );
        if ( $options['market'] === '' ) {
            $options['market'] = $defaults['market'];
        }

        $options['lang'] = strtolower( substr( preg_replace( '/[^a-z]/i', '', (string) $options['lang'] ), 0, 5 ) );
        if ( $options['lang'] === '' ) {
            $options['lang'] = $defaults['lang'];
        }

        $options['base_url'] = self::normalize_base_url( $options['base_url'] );
        if ( $options['base_url'] === '' ) {
            $options['base_url'] = self::normalize_base_url( $defaults['base_url'] );
        }

        $allowed_sep = [ 'COMMA', 'LINE' ];
        if ( ! in_array( $options['oemiam_separator'], $allowed_sep, true ) ) {
            $options['oemiam_separator'] = 'LINE';
        }

        $options['omit_pdfs_default']   = ! empty( $options['omit_pdfs_default'] ) ? 1 : 0;
        $options['omit_images_default'] = ! empty( $options['omit_images_default'] ) ? 1 : 0;
        $options['exact_match_default'] = ! empty( $options['exact_match_default'] ) ? 1 : 0;

        $options['safe_fill_limit']     = max( 0, (int) $options['safe_fill_limit'] );
        $options['sync_safe_fill_refs'] = ! empty( $options['sync_safe_fill_refs'] ) ? 1 : 0;

        $options['notify']  = is_string( $options['notify'] ) ? trim( $options['notify'] ) : '';
        $options['batch']   = max( 1, (int) $options['batch'] );
        $options['logfile'] = is_string( $options['logfile'] ) ? (string) $options['logfile'] : '';
        $options['debug']   = ! empty( $options['debug'] ) ? 1 : 0;

        $options['_ver'] = 2;

        $allowed_keys = array_fill_keys( array_keys( $defaults ), true );
        $allowed_keys['_ver'] = true;

        return array_intersect_key( $options, $allowed_keys );
    }

    private static function migrate_legacy_keys( array $options ) {
        if ( isset( $options['provider_id'] ) && ! isset( $options['provider'] ) ) {
            $options['provider'] = (int) $options['provider_id'];
        }

        if ( isset( $options['country'] ) && ! isset( $options['market'] ) ) {
            $options['market'] = (string) $options['country'];
        }

        if ( isset( $options['language'] ) && ! isset( $options['lang'] ) ) {
            $options['lang'] = (string) $options['language'];
        }

        if ( isset( $options['sep'] ) && ! isset( $options['oemiam_separator'] ) ) {
            $sep = strtoupper( (string) $options['sep'] );
            $options['oemiam_separator'] = $sep === 'COMMA' ? 'COMMA' : 'LINE';
        }

        if ( isset( $options['legacy_endpoint'] ) ) {
            $base   = isset( $options['base_url'] ) ? rtrim( (string) $options['base_url'], '/' ) : '';
            $legacy = '/' . ltrim( (string) $options['legacy_endpoint'], '/' );
            if ( $base !== '' && stripos( $base, 'jsonendpoint' ) === false ) {
                $options['base_url'] = rtrim( $base, '/' ) . $legacy;
            }
            unset( $options['legacy_endpoint'] );
        }

        if ( isset( $options['safe_fill_limit'] ) ) {
            $options['safe_fill_limit'] = max( 0, (int) $options['safe_fill_limit'] );
        }

        if ( isset( $options['batch'] ) ) {
            $options['batch'] = max( 1, (int) $options['batch'] );
        }

        if ( isset( $options['debug'] ) ) {
            $options['debug'] = ! empty( $options['debug'] ) ? 1 : 0;
        }

        return $options;
    }

    /** Devuelve opciones normalizadas (merge con defaults) */
    public static function get() {
        $current = get_option( self::OPTION, [] );
        if ( ! is_array( $current ) || empty( $current ) ) {
            $legacy = get_option( self::LEGACY_OPTION, [] );
            if ( is_array( $legacy ) && ! empty( $legacy ) ) {
                $current = array_merge( $legacy, $current );
            }
        }

        $normalized = self::normalize_options_array( $current );

        $stored = get_option( self::OPTION, [] );
        if ( $stored !== $normalized ) {
            update_option( self::OPTION, $normalized );
        }

        return $normalized;
    }

    /** Página de ajustes (sin legacy endpoint) */
    public static function render() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        if ( isset( $_POST['tt24_save'] ) ) {
            check_admin_referer( 'tt24_tec_opts' );

            $existing = self::get();

            $sep = strtoupper( sanitize_text_field( $_POST['oemiam_separator'] ?? 'LINE' ) );
            if ( ! in_array( $sep, [ 'COMMA', 'LINE' ], true ) ) {
                $sep = 'LINE';
            }

            $opts = [
                'api_key'   => sanitize_text_field( $_POST['api_key']  ?? '' ),
                'provider'  => absint( $_POST['provider'] ?? 0 ),
                'supplier_id' => absint( $_POST['supplier_id'] ?? 0 ),
                'market'    => sanitize_text_field( $_POST['market']   ?? '' ),
                'lang'      => sanitize_text_field( $_POST['lang']     ?? '' ),
                'base_url'  => self::normalize_base_url( (string) ( $_POST['base_url'] ?? '' ) ),

                'oemiam_separator' => $sep,

                // Preferencias del importador
                'omit_pdfs_default'   => isset( $_POST['omit_pdfs_default'] )   ? 1 : 0,
                'omit_images_default' => isset( $_POST['omit_images_default'] ) ? 1 : 0,
                'exact_match_default' => isset( $_POST['exact_match_default'] ) ? 1 : 0,
                'safe_fill_limit'     => max( 0, absint( $_POST['safe_fill_limit'] ?? 50 ) ),
                'sync_safe_fill_refs' => isset( $_POST['sync_safe_fill_refs'] ) ? 1 : 0,

                'notify'  => $existing['notify'] ?? '',
                'batch'   => $existing['batch'] ?? 200,
                'logfile' => $existing['logfile'] ?? '',
                'debug'   => $existing['debug'] ?? 0,

                '_ver' => 2,
            ];

            update_option( self::OPTION, $opts );

            echo '<div class="updated"><p>' . esc_html__( 'Ajustes guardados.', 'tt24' ) . '</p></div>';
        }

        $o = self::get(); // mezcla con defaults()

        ?>
        <div class="wrap">
            <h1>TT24 TecAlliance</h1>

            <form method="post">
                <?php wp_nonce_field( 'tt24_tec_opts' ); ?>

                <h2 class="title"><?php echo esc_html__( 'Ajustes TecAlliance', 'tt24' ); ?></h2>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="base_url"><?php echo esc_html__( 'Base URL (completa)', 'tt24' ); ?></label></th>
                        <td>
                            <input id="base_url" name="base_url" type="url" class="regular-text code"
                                   value="<?php echo esc_attr( $o['base_url'] ); ?>"
                                   placeholder="https://webservice.tecalliance.services/pegasus-3-0/services/TecdocToCatDLB.jsonEndpoint">
                            <p class="description">
                                <?php echo esc_html__( 'Debe incluir el endpoint JSON completo (DLB). Ejemplo:', 'tt24' ); ?><br>
                                <code>https://webservice.tecalliance.services/pegasus-3-0/services/TecdocToCatDLB.jsonEndpoint</code>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="api_key">X-Api-Key</label></th>
                        <td><input id="api_key" name="api_key" type="text" class="regular-text" value="<?php echo esc_attr( $o['api_key'] ); ?>"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="provider"><?php echo esc_html__( 'Provider ID', 'tt24' ); ?></label></th>
                        <td><input id="provider" name="provider" type="number" value="<?php echo (int) $o['provider']; ?>"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="supplier_id"><?php echo esc_html__( 'Lieferant (Marke) ID', 'tt24' ); ?></label></th>
                        <td><input id="supplier_id" name="supplier_id" type="number" value="<?php echo (int) $o['supplier_id']; ?>"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="market"><?php echo esc_html__( 'Market (country)', 'tt24' ); ?></label></th>
                        <td><input id="market" name="market" type="text" value="<?php echo esc_attr( $o['market'] ); ?>"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="lang"><?php echo esc_html__( 'Language', 'tt24' ); ?></label></th>
                        <td><input id="lang" name="lang" type="text" value="<?php echo esc_attr( $o['lang'] ); ?>"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="oemiam_separator"><?php echo esc_html__( 'OEM/IAM‑Trennzeichen (comma/line)', 'tt24' ); ?></label></th>
                        <td>
                            <select id="oemiam_separator" name="oemiam_separator">
                                <option value="COMMA" <?php selected( $o['oemiam_separator'], 'COMMA' ); ?>><?php echo esc_html__( 'COMMA (comas)', 'tt24' ); ?></option>
                                <option value="LINE"  <?php selected( $o['oemiam_separator'], 'LINE' );  ?>><?php echo esc_html__( 'LINE (saltos de línea)', 'tt24' ); ?></option>
                            </select>
                            <p class="description"><?php echo esc_html__( 'Define cómo se separan las referencias OEM/IAM en el importador.', 'tt24' ); ?></p>
                        </td>
                    </tr>
                </table>

                <h2 class="title"><?php echo esc_html__( 'Preferencias del importador (por defecto)', 'tt24' ); ?></h2>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><?php echo esc_html__( 'PDFs überspringen', 'tt24' ); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="omit_pdfs_default" value="1" <?php checked( ! empty( $o['omit_pdfs_default'] ) ); ?>>
                                <?php echo esc_html__( 'Marcar por defecto', 'tt24' ); ?>
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php echo esc_html__( 'Bilder überspringen', 'tt24' ); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="omit_images_default" value="1" <?php checked( ! empty( $o['omit_images_default'] ) ); ?>>
                                <?php echo esc_html__( 'Marcar por defecto', 'tt24' ); ?>
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php echo esc_html__( 'Exakte Übereinstimmung', 'tt24' ); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="exact_match_default" value="1" <?php checked( ! empty( $o['exact_match_default'] ) ); ?>>
                                <?php echo esc_html__( 'Marcar por defecto', 'tt24' ); ?>
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php echo esc_html__( 'Safe-fill Ref limit', 'tt24' ); ?></th>
                        <td>
                            <input type="number" name="safe_fill_limit" value="<?php echo (int) $o['safe_fill_limit']; ?>" min="0" step="1">
                            <p class="description"><?php echo esc_html__( '0 = kein Limit für Ref-Produkte.', 'tt24' ); ?></p>
                            <p class="description"><?php echo esc_html__( 'Maximum Ref products per article when safe-fill is enabled (per run).', 'tt24' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php echo esc_html__( 'Ref-Produkte (Safe-Fill) ebenfalls synchronisieren', 'tt24' ); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="sync_safe_fill_refs" value="1" <?php checked( ! empty( $o['sync_safe_fill_refs'] ) ); ?>>
                                <?php echo esc_html__( 'Aktiviert Safe-Fill für Ref-Produkte im monatlichen OEM/IAM Sync.', 'tt24' ); ?>
                            </label>
                        </td>
                    </tr>
                </table>

                <p>
                    <button class="button button-primary" name="tt24_save" value="1">
                        <?php echo esc_html__( 'Speichern', 'tt24' ); ?>
                    </button>
                    <button type="button" class="button"
                            onclick="document.getElementById('base_url').value='<?php echo esc_js( self::defaults()['base_url'] ); ?>'">
                        <?php echo esc_html__( 'Restaurar URL por defecto', 'tt24' ); ?>
                    </button>
                </p>
            </form>
        </div>
        <?php
    }

    /** Migra opciones antiguas que tenían base_url + legacy_endpoint */
    public static function maybe_migrate_legacy() {
        $current = get_option( self::OPTION, [] );
        if ( ( ! is_array( $current ) || empty( $current ) ) ) {
            $legacy = get_option( self::LEGACY_OPTION, [] );
            if ( is_array( $legacy ) && ! empty( $legacy ) ) {
                $current = array_merge( $legacy, $current );
            }
        }

        $normalized = self::normalize_options_array( $current );
        update_option( self::OPTION, $normalized );
    }

    /** Normaliza y valida la Base URL (debe ser http/https y sin slash final) */
    private static function normalize_base_url( $url ) {
        $url = trim( (string) $url );
        if ( $url === '' ) return '';
        if ( ! preg_match( '#^https?://#i', $url ) ) return '';
        return rtrim( $url, '/' );
    }
}

endif;
