<?php
/*
 * Plugin Name: WebOps hardening
 * Description: Hides CMS and plugin versions, turns off XML-RPC.
 */

remove_action('wp_head', 'wp_generator');
add_filter('the_generator', '__return_empty_string');
add_filter('xmlrpc_enabled', '__return_false');
