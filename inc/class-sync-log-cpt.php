<?php
namespace TT24_VF;
if (!defined('ABSPATH')) exit;

class Sync_Log_CPT {
  const CPT = 'tt24_sync_log';

  public static function init(){
    add_action('init', [__CLASS__, 'register']);
  }

  public static function register(){
    $labels = array(
      'name'               => 'Registros de sincronización',
      'singular_name'      => 'Registro de sincronización',
      'menu_name'          => 'Registros de sincronización',
      'name_admin_bar'     => 'TT24 Sync Log',
      'add_new'            => 'Añadir nuevo',
      'add_new_item'       => 'Añadir log',
      'new_item'           => 'Nuevo log',
      'edit_item'          => 'Editar log',
      'view_item'          => 'Ver log',
      'all_items'          => 'Todos los logs',
      'search_items'       => 'Buscar logs',
    );
    $args = array(
      'labels'             => $labels,
      'public'             => false,
      'show_ui'            => true,
      'show_in_menu' => false,
      'show_in_admin_bar'  => true,
      'menu_position'      => 26,
      'menu_icon'          => 'dashicons-update',
      'supports'           => array('title','editor'),
      'capability_type'    => 'post',
    );
    register_post_type(self::CPT, $args);
  }

  public static function add($summary = array(), $context = array()){
    $title = 'TT24 Sync ' . current_time('mysql');
    $body  = "Resumen:\n" . print_r($summary, true) . "\n\nContexto:\n" . print_r($context, true);
    $post_id = wp_insert_post(array(
      'post_type'   => self::CPT,
      'post_status' => 'publish',
      'post_title'  => $title,
      'post_content'=> $body,
    ));
    if ($post_id && !is_wp_error($post_id)) {
      foreach ($summary as $k=>$v){ update_post_meta($post_id, '_tt24_'.$k, $v); }
      foreach ($context as $k=>$v){ update_post_meta($post_id, '_tt24_ctx_'.$k, $v); }
    }
    return $post_id;
  }
}
