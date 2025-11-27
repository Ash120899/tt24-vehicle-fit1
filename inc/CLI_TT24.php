<?php
namespace TT24_VF;
if (!defined('ABSPATH')) exit;

if (defined('WP_CLI') && WP_CLI) {
  class CLI_TT24 {
    /**
     * OEM/IAM refresh for a single product (by ID or SKU).
     *
     * ## OPTIONS
     * [--id=<post_id>]
     * [--sku=<sku>]
     *
     * ## EXAMPLES
     *   wp tt24 oemiam --id=41664
     *   wp tt24 oemiam --sku=130332
     *
     * @subcommand oemiam
     * @when after_wp_load
     */
    public function oemiam($args, $assoc_args) {
      if (!class_exists('\TT24_VF\CLI_OEMIAM')) {
        \WP_CLI::error('CLI_OEMIAM not loaded');
      }
      \TT24_VF\CLI_OEMIAM::run($args, $assoc_args);
    }
  }

  add_action('cli_init', function(){
    \WP_CLI::add_command('tt24 oemiam', ['\\TT24_VF\\CLI_OEMIAM','run']);
    \WP_CLI::add_command('tt24', '\\TT24_VF\\CLI_TT24');
    \WP_CLI::add_command('tt24vf', '\\TT24_VF\\CLI_TT24'); // alias
  });
}
