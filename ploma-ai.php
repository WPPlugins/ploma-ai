<?php
/**
 * Plugin Name:       Ploma AI
 * Plugin URI:        https://www.ploma.in/integrations
 * Description:       Publishes the SEO articles Ploma writes for your site as WordPress posts, with pictures, category, FAQs and SEO fields. Needs a Ploma account (free to start).
 * Version:           1.4.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Ploma
 * Author URI:        https://www.ploma.in
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       ploma-ai
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const PLOMA_OPT_KEY    = 'ploma_connection_key';
const PLOMA_OPT_SERVER = 'ploma_server_url';
const PLOMA_DEFAULT_SERVER = 'https://write.ploma.in';
const PLOMA_OLD_SERVER = 'https://content.datablue.dev';
const PLOMA_OPT_STATUS = 'ploma_last_sync';
const PLOMA_CRON_HOOK  = 'ploma_sync_event';
const PLOMA_META_PLAN  = '_ploma_plan_id';
// Whether the post itself shows the takeaways box, and the FAQ section when Ploma AI sends the questions separately.
// Off, they are only kept in the post meta below, for a theme that shows them its own way.
const PLOMA_OPT_SHOW_TAKEAWAYS = 'ploma_show_takeaways';
const PLOMA_OPT_SHOW_FAQS      = 'ploma_show_faqs';
// Post meta holding them as data: ploma_takeaways (list of strings), ploma_faqs (list of { question, answer }).
const PLOMA_META_TAKEAWAYS = 'ploma_takeaways';
const PLOMA_META_FAQS      = 'ploma_faqs';
// The questions exactly as the post shows them (its FAQ section in the body, or the list above), for FAQPage structured data.
const PLOMA_META_FAQ_SCHEMA = 'ploma_faq_schema';
const PLOMA_INTERVAL       = 'ploma_every_minute';
// The plans; tagged so Ploma can tell visits that came from the plugin.
const PLOMA_PRICING_URL = 'https://www.ploma.in/pricing?ref=wp-plugin';
// "Connect to Ploma": the state sent with the trip to Ploma, kept per admin for 30 minutes, and the message shown after.
const PLOMA_CONNECT_STATE  = 'ploma_connect_state_';
const PLOMA_CONNECT_NOTICE = 'ploma_connect_notice_';

/** The Ploma AI server to talk to. Override in wp-config.php with define( 'PLOMA_SERVER_URL', '…' ). */
function ploma_server_url() {
	if ( defined( 'PLOMA_SERVER_URL' ) ) {
		return untrailingslashit( PLOMA_SERVER_URL );
	}
	$url = untrailingslashit( (string) get_option( PLOMA_OPT_SERVER, PLOMA_DEFAULT_SERVER ) );
	// Ploma moved from content.datablue.dev to write.ploma.in. The settings page saved the old default into the
	// option on many sites, so that value is read as the new address; any other saved address is kept as it is.
	return ( '' === $url || PLOMA_OLD_SERVER === $url ) ? PLOMA_DEFAULT_SERVER : $url;
}

/**
 * Where Connect to Ploma opens: the same address as the server on write.ploma.in. Only a test setup where Ploma's app and
 * server run on different addresses needs define( 'PLOMA_APP_URL', '…' ) in wp-config.php.
 */
function ploma_app_url() {
	return defined( 'PLOMA_APP_URL' ) ? untrailingslashit( PLOMA_APP_URL ) : ploma_server_url();
}

/* -------------------------------------------------------------------------
 * Scheduling
 * ---------------------------------------------------------------------- */

add_filter(
	'cron_schedules',
	function ( $schedules ) {
		$schedules[ PLOMA_INTERVAL ] = array(
			'interval' => 60,
			'display'  => 'Every minute',
		);
		return $schedules;
	}
);

/** Checks every minute; a site upgraded from the five-minute schedule is moved over. */
function ploma_schedule() {
	if ( wp_get_schedule( PLOMA_CRON_HOOK ) === PLOMA_INTERVAL ) {
		return;
	}
	wp_clear_scheduled_hook( PLOMA_CRON_HOOK );
	wp_schedule_event( time() + 10, PLOMA_INTERVAL, PLOMA_CRON_HOOK );
}

register_activation_hook( __FILE__, 'ploma_schedule' );
add_action( 'init', 'ploma_schedule' );

register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( PLOMA_CRON_HOOK );
	}
);

add_action( PLOMA_CRON_HOOK, 'ploma_sync' );

/* -------------------------------------------------------------------------
 * Talking to Ploma AI
 * ---------------------------------------------------------------------- */

/** @return array|WP_Error The decoded JSON body. */
function ploma_request( $method, $path, $body = null ) {
	$key = trim( (string) get_option( PLOMA_OPT_KEY, '' ) );
	if ( '' === $key ) {
		return new WP_Error( 'ploma_no_key', 'Add your connection key first.' );
	}

	$args = array(
		'method'  => $method,
		'timeout' => 30,
		'headers' => array(
			'Authorization' => 'Bearer ' . $key,
			'Accept'        => 'application/json',
			'X-Ploma-Site'  => home_url(),
		),
	);
	if ( null !== $body ) {
		$args['headers']['Content-Type'] = 'application/json';
		$args['body']                    = wp_json_encode( $body );
	}

	$res = wp_remote_request( ploma_server_url() . '/api/wp' . $path, $args );
	if ( is_wp_error( $res ) ) {
		return $res;
	}

	$code = wp_remote_retrieve_response_code( $res );
	$data = json_decode( wp_remote_retrieve_body( $res ), true );
	if ( $code < 200 || $code >= 300 ) {
		$message = is_array( $data ) && ! empty( $data['error'] ) ? $data['error'] : 'Ploma AI answered ' . $code . '.';
		return new WP_Error( 'ploma_http_' . $code, $message );
	}
	return is_array( $data ) ? $data : array();
}

/* -------------------------------------------------------------------------
 * Turning an article into a post
 * ---------------------------------------------------------------------- */

/**
 * Downloads an image into the media library and returns its attachment id, or 0. A picture that can't be downloaded
 * is skipped and logged (to the PHP error log); the post is still made without it.
 */
function ploma_sideload( $url, $post_id, $alt ) {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';

	$id = media_sideload_image( esc_url_raw( $url ), $post_id, $alt, 'id' );
	if ( is_wp_error( $id ) ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- noted only when debugging is on.
			error_log( sprintf( '[ploma] Skipped a picture for post %d (%s): %s', (int) $post_id, $url, $id->get_error_message() ) );
		}
		return 0;
	}
	if ( '' !== $alt ) {
		update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( $alt ) );
	}
	return (int) $id;
}

/** Replaces every image the body points at with a copy in this site's media library. */
function ploma_localise_images( $html, $post_id ) {
	return preg_replace_callback(
		'/<img\b[^>]*>/i',
		function ( $m ) use ( $post_id ) {
			$tag = $m[0];
			if ( ! preg_match( '/\bsrc="([^"]+)"/i', $tag, $src ) ) {
				return $tag;
			}
			$alt = preg_match( '/\balt="([^"]*)"/i', $tag, $a ) ? html_entity_decode( $a[1] ) : '';
			$id  = ploma_sideload( $src[1], $post_id, $alt );
			if ( ! $id ) {
				return $tag;
			}
			$local = wp_get_attachment_url( $id );
			return $local ? str_replace( $src[1], esc_url( $local ), $tag ) : $tag;
		},
		$html
	);
}

/** Fills the SEO plugin's title and description fields, whichever one is active. */
function ploma_set_seo( $post_id, $title, $description ) {
	update_post_meta( $post_id, '_yoast_wpseo_title', $title );
	update_post_meta( $post_id, '_yoast_wpseo_metadesc', $description );
	update_post_meta( $post_id, 'rank_math_title', $title );
	update_post_meta( $post_id, 'rank_math_description', $description );
	update_post_meta( $post_id, '_aioseo_title', $title );
	update_post_meta( $post_id, '_aioseo_description', $description );
}

/** Whether an on/off option is on; both are on until turned off in Settings → Ploma AI. */
function ploma_option_on( $name ) {
	return '0' !== (string) get_option( $name, '1' );
}

/** The takeaways as a box for the top of the post. */
function ploma_takeaways_html( $items ) {
	$list = '';
	foreach ( $items as $item ) {
		$list .= '<li>' . esc_html( $item ) . '</li>';
	}
	return '<div class="ploma-takeaways"><p><strong>Key takeaways</strong></p><ul>' . $list . '</ul></div>';
}

/** The questions as a section for the end of the post. */
function ploma_faqs_html( $faqs ) {
	$out = '<h2>Frequently asked questions</h2>';
	foreach ( $faqs as $faq ) {
		$out .= '<h3>' . esc_html( $faq['question'] ) . '</h3><p>' . esc_html( $faq['answer'] ) . '</p>';
	}
	return '<div class="ploma-faqs">' . $out . '</div>';
}

/** The takeaways and questions sent with the article, cleaned. */
function ploma_parts( $article ) {
	$takeaways = array_values( array_filter( array_map( 'sanitize_text_field', (array) ( $article['takeaways'] ?? array() ) ) ) );
	$faqs      = array();
	foreach ( (array) ( $article['faqs'] ?? array() ) as $faq ) {
		$q = sanitize_text_field( $faq['question'] ?? '' );
		$a = sanitize_textarea_field( $faq['answer'] ?? '' );
		if ( '' !== $q && '' !== $a ) {
			$faqs[] = array( 'question' => $q, 'answer' => $a );
		}
	}
	return array( $takeaways, $faqs );
}

/** The questions for FAQ structured data, as sent with the article (faqSchema), cleaned. Null when Ploma AI didn't send the list (an older server). */
function ploma_faq_schema_list( $article ) {
	if ( ! isset( $article['faqSchema'] ) || ! is_array( $article['faqSchema'] ) ) {
		return null;
	}
	$list = array();
	foreach ( $article['faqSchema'] as $faq ) {
		$q = sanitize_text_field( $faq['question'] ?? '' );
		$a = sanitize_textarea_field( $faq['answer'] ?? '' );
		if ( '' !== $q && '' !== $a ) {
			$list[] = array( 'question' => $q, 'answer' => $a );
		}
	}
	return $list;
}

/** Keeps them as post meta, and in ACF fields of the same name when the site has those. */
function ploma_save_parts( $post_id, $takeaways, $faqs ) {
	update_post_meta( $post_id, PLOMA_META_TAKEAWAYS, $takeaways );
	update_post_meta( $post_id, PLOMA_META_FAQS, $faqs );
	if ( ! function_exists( 'update_field' ) || ! function_exists( 'get_field_object' ) ) {
		return;
	}
	foreach ( array( 'takeaways', 'key_takeaways' ) as $name ) {
		if ( $takeaways && get_field_object( $name, $post_id ) ) {
			update_field( $name, implode( "\n", $takeaways ), $post_id );
			break;
		}
	}
	foreach ( array( 'faqs', 'faq' ) as $name ) {
		$field = $faqs ? get_field_object( $name, $post_id ) : false;
		if ( $field ) {
			$rows = 'repeater' === ( $field['type'] ?? '' ) ? $faqs : implode( "\n\n", array_map( fn( $f ) => $f['question'] . "\n" . $f['answer'], $faqs ) );
			update_field( $name, $rows, $post_id );
			break;
		}
	}
}

/** The category's id by name, made when the site doesn't have it yet. 0 when it can't be. */
function ploma_category_id( $name ) {
	$name = sanitize_text_field( (string) $name );
	if ( '' === $name ) {
		return 0;
	}
	$term = term_exists( $name, 'category' );
	if ( ! $term ) {
		$term = wp_insert_term( $name, 'category' );
	}
	return is_wp_error( $term ) || ! $term ? 0 : (int) ( is_array( $term ) ? $term['term_id'] : $term );
}

/** @return int|WP_Error The post id. */
function ploma_create_or_update( $article ) {
	// The post already made for this article, so sending it again updates it instead of making a second post. Once per
	// article received, never on a page view.
	$existing = get_posts(
		array(
			'post_type'      => 'post',
			'post_status'    => 'any',
			'meta_key'       => PLOMA_META_PLAN, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'     => $article['id'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'fields'         => 'ids',
			'posts_per_page' => 1,
		)
	);
	$post_id = $existing ? (int) $existing[0] : 0;

	$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
	$post   = array(
		'post_type'    => 'post',
		'post_title'   => sanitize_text_field( $article['title'] ),
		'post_name'    => sanitize_title( $article['slug'] ),
		'post_excerpt' => sanitize_textarea_field( $article['excerpt'] ),
		'post_content' => wp_kses_post( $article['html'] ),
		'post_status'  => 'draft',
	);
	$final_status = 'publish' === $article['status'] ? 'publish' : 'draft';
	$dates        = array();
	if ( 'publish' === $final_status && ! empty( $article['publishAt'] ) ) {
		$dates['post_date_gmt'] = gmdate( 'Y-m-d H:i:s', strtotime( $article['publishAt'] ) );
		$dates['post_date']     = get_date_from_gmt( $dates['post_date_gmt'] );
	}
	if ( $post_id ) {
		$post['ID'] = $post_id;
	} elseif ( $admins ) {
		$post['post_author'] = (int) $admins[0];
	}

	// Saved as a draft first so the images have a post to belong to.
	$post_id = wp_insert_post( $post, true );
	if ( is_wp_error( $post_id ) ) {
		return $post_id;
	}
	update_post_meta( $post_id, PLOMA_META_PLAN, $article['id'] );

	$content = ploma_localise_images( $post['post_content'], $post_id );

	list( $takeaways, $faqs ) = ploma_parts( $article );
	ploma_save_parts( $post_id, $takeaways, $faqs );
	$faq_schema = ploma_faq_schema_list( $article );
	if ( null !== $faq_schema ) {
		update_post_meta( $post_id, PLOMA_META_FAQ_SCHEMA, $faq_schema );
	}
	if ( $takeaways && ploma_option_on( PLOMA_OPT_SHOW_TAKEAWAYS ) ) {
		$content = ploma_takeaways_html( $takeaways ) . $content;
	}
	// The body only lacks the questions when Ploma AI took them out to send separately; put them back at the end.
	if ( $faqs && ! empty( $article['faqsOutsideBody'] ) && ploma_option_on( PLOMA_OPT_SHOW_FAQS ) ) {
		$content .= ploma_faqs_html( $faqs );
	}
	$category = ploma_category_id( $article['category'] ?? '' );
	if ( $category ) {
		wp_set_post_categories( $post_id, array( $category ), false );
	}
	if ( ! empty( $article['featuredImage']['url'] ) ) {
		$thumb = ploma_sideload( $article['featuredImage']['url'], $post_id, (string) $article['featuredImage']['alt'] );
		if ( $thumb ) {
			set_post_thumbnail( $post_id, $thumb );
		}
	}
	ploma_set_seo( $post_id, sanitize_text_field( $article['metaTitle'] ), sanitize_text_field( $article['metaDescription'] ) );

	$done = wp_update_post(
		array_merge(
			array(
				'ID'           => $post_id,
				'post_content' => $content,
				'post_status'  => $final_status,
			),
			$dates
		),
		true
	);
	return is_wp_error( $done ) ? $done : $post_id;
}

/* -------------------------------------------------------------------------
 * The sync itself
 * ---------------------------------------------------------------------- */

function ploma_sync() {
	if ( get_transient( 'ploma_sync_lock' ) ) {
		return;
	}
	set_transient( 'ploma_sync_lock', 1, 120 );

	$result = ploma_request( 'GET', '/articles' );
	if ( is_wp_error( $result ) ) {
		update_option( PLOMA_OPT_STATUS, array( 'time' => time(), 'ok' => false, 'message' => $result->get_error_message() ), false );
		delete_transient( 'ploma_sync_lock' );
		return;
	}

	$made   = 0;
	$errors = array();
	foreach ( (array) ( $result['articles'] ?? array() ) as $article ) {
		$post_id = ploma_create_or_update( $article );
		if ( is_wp_error( $post_id ) ) {
			$errors[] = $post_id->get_error_message();
			ploma_request( 'POST', '/articles/' . rawurlencode( $article['id'] ) . '/fail', array( 'error' => $post_id->get_error_message() ) );
			continue;
		}
		$status = get_post_status( $post_id );
		ploma_request(
			'POST',
			'/articles/' . rawurlencode( $article['id'] ) . '/ack',
			array(
				'postId'  => $post_id,
				'url'     => get_permalink( $post_id ),
				'editUrl' => admin_url( 'post.php?post=' . $post_id . '&action=edit' ),
				'status'  => 'publish' === $status || 'future' === $status ? 'publish' : 'draft',
			)
		);
		$made++;
	}

	update_option(
		PLOMA_OPT_STATUS,
		array(
			'time'    => time(),
			'ok'      => empty( $errors ),
			'message' => $errors ? implode( ' ', $errors ) : ( $made ? "Created or updated $made post(s)." : 'Connected. Nothing waiting.' ),
		),
		false
	);
	delete_transient( 'ploma_sync_lock' );
}

/**
 * FAQPage structured data for a post Ploma AI wrote: the questions as the post shows them (also when they are in the body),
 * or, for a post synced before Ploma AI sent that list, the questions it sent for the FAQ field.
 */
add_action(
	'wp_head',
	function () {
		if ( ! is_singular( 'post' ) ) {
			return;
		}
		$faqs = metadata_exists( 'post', get_the_ID(), PLOMA_META_FAQ_SCHEMA )
			? get_post_meta( get_the_ID(), PLOMA_META_FAQ_SCHEMA, true )
			: get_post_meta( get_the_ID(), PLOMA_META_FAQS, true );
		if ( ! is_array( $faqs ) || ! $faqs ) {
			return;
		}
		$entities = array();
		foreach ( $faqs as $faq ) {
			$entities[] = array(
				'@type'          => 'Question',
				'name'           => $faq['question'],
				'acceptedAnswer' => array( '@type' => 'Answer', 'text' => $faq['answer'] ),
			);
		}
		wp_print_inline_script_tag(
			wp_json_encode( array( '@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $entities ), JSON_HEX_TAG | JSON_UNESCAPED_SLASHES ),
			array( 'type' => 'application/ld+json' )
		);
	}
);

/* -------------------------------------------------------------------------
 * Settings page
 * ---------------------------------------------------------------------- */

add_action(
	'admin_menu',
	function () {
		add_options_page( 'Ploma AI', 'Ploma AI', 'manage_options', 'ploma-ai', 'ploma_settings_page' );
	}
);

// A Settings link next to Deactivate on the Plugins screen.
add_filter(
	'plugin_action_links_' . plugin_basename( __FILE__ ),
	function ( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=ploma-ai' ) ) . '">Settings</a>' );
		return $links;
	}
);

add_action(
	'admin_init',
	function () {
		register_setting( 'ploma', PLOMA_OPT_KEY, array( 'sanitize_callback' => 'sanitize_text_field' ) );
		register_setting( 'ploma', PLOMA_OPT_SERVER, array( 'sanitize_callback' => 'esc_url_raw' ) );
		$on_off = array( 'sanitize_callback' => fn( $v ) => $v ? '1' : '0', 'default' => '1' );
		register_setting( 'ploma', PLOMA_OPT_SHOW_TAKEAWAYS, $on_off );
		register_setting( 'ploma', PLOMA_OPT_SHOW_FAQS, $on_off );
	}
);

add_action(
	'admin_post_ploma_sync_now',
	function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'ploma_sync_now' );
		ploma_sync();
		wp_safe_redirect( admin_url( 'options-general.php?page=ploma-ai' ) );
		exit;
	}
);

/* -------------------------------------------------------------------------
 * Connect to Ploma: sign in to Ploma, pick the project, and the key is saved here. The browser only carries a
 * one-time code back; this site trades it for the key with Ploma directly.
 * ---------------------------------------------------------------------- */

function ploma_settings_url() {
	return admin_url( 'options-general.php?page=ploma-ai' );
}

/** A message for this admin on the settings page, once. */
function ploma_connect_notice( $ok, $message ) {
	set_transient( PLOMA_CONNECT_NOTICE . get_current_user_id(), array( 'ok' => (bool) $ok, 'message' => (string) $message ), 5 * MINUTE_IN_SECONDS );
}

add_action(
	'admin_post_ploma_connect',
	function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'ploma_connect' );
		$state = wp_generate_password( 32, false, false );
		set_transient( PLOMA_CONNECT_STATE . get_current_user_id(), $state, 30 * MINUTE_IN_SECONDS );
		$url = add_query_arg(
			array(
				'site'   => rawurlencode( home_url() ),
				'return' => rawurlencode( admin_url( 'admin-post.php?action=ploma_connect_return' ) ),
				'state'  => rawurlencode( $state ),
			),
			ploma_app_url() . '/connect/wordpress'
		);
		$ploma_host = wp_parse_url( ploma_app_url(), PHP_URL_HOST );
		add_filter(
			'allowed_redirect_hosts',
			function ( $hosts ) use ( $ploma_host ) {
				$hosts[] = $ploma_host;
				return $hosts;
			}
		);
		wp_safe_redirect( $url );
		exit;
	}
);

add_action(
	'admin_post_ploma_connect_return',
	function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		// No nonce on the way back from Ploma: the state below, made for this admin before leaving, does that job.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code  = isset( $_GET['ploma_code'] ) ? sanitize_text_field( wp_unslash( $_GET['ploma_code'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$expected = get_transient( PLOMA_CONNECT_STATE . get_current_user_id() );

		if ( '' === $code ) {
			ploma_connect_notice( false, 'Connecting was cancelled. Nothing changed.' );
		} elseif ( ! is_string( $expected ) || '' === $state || ! hash_equals( $expected, $state ) ) {
			ploma_connect_notice( false, 'That connect link has expired. Click Connect to Ploma again.' );
		} else {
			delete_transient( PLOMA_CONNECT_STATE . get_current_user_id() );
			$res = wp_remote_post(
				ploma_server_url() . '/api/wp-connect/exchange',
				array(
					'timeout' => 30,
					'headers' => array(
						'Content-Type' => 'application/json',
						'Accept'       => 'application/json',
						'X-Ploma-Site' => home_url(),
					),
					'body'    => wp_json_encode( array( 'code' => $code ) ),
				)
			);
			$data = is_wp_error( $res ) ? null : json_decode( wp_remote_retrieve_body( $res ), true );
			if ( is_array( $data ) && ! empty( $data['key'] ) && 200 === wp_remote_retrieve_response_code( $res ) ) {
				update_option( PLOMA_OPT_KEY, sanitize_text_field( $data['key'] ) );
				ploma_connect_notice( true, 'Connected to Ploma. New articles arrive here within a minute of their publish time.' );
			} elseif ( is_wp_error( $res ) ) {
				ploma_connect_notice( false, "Couldn't reach Ploma: " . $res->get_error_message() );
			} else {
				ploma_connect_notice( false, is_array( $data ) && ! empty( $data['error'] ) ? (string) $data['error'] : "Couldn't connect. Click Connect to Ploma again." );
			}
		}
		wp_safe_redirect( ploma_settings_url() );
		exit;
	}
);

// Logged out of WordPress while on Ploma: log in, then this same return address finishes connecting.
add_action( 'admin_post_nopriv_ploma_connect_return', 'auth_redirect' );

function ploma_settings_page() {
	$status    = get_option( PLOMA_OPT_STATUS );
	$connected = '' !== trim( (string) get_option( PLOMA_OPT_KEY, '' ) );
	$notice    = get_transient( PLOMA_CONNECT_NOTICE . get_current_user_id() );
	if ( $notice ) {
		delete_transient( PLOMA_CONNECT_NOTICE . get_current_user_id() );
	}
	?>
	<div class="wrap">
		<h1>Ploma AI</h1>
		<p>Ploma plans topics for your site, writes the articles with pictures, and this plugin publishes them here as posts.</p>
		<?php if ( is_array( $notice ) ) : ?>
			<div class="notice <?php echo esc_attr( $notice['ok'] ? 'notice-success' : 'notice-error' ); ?> inline"><p><?php echo esc_html( $notice['message'] ); ?></p></div>
		<?php endif; ?>
		<?php if ( ! $connected ) : ?>
			<div class="notice notice-info inline">
				<p><strong>Connect this site to Ploma.</strong> Sign in to Ploma, or create a free account and get your first 2 articles written for this site, then pick the project. The key is filled in for you.</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="ploma_connect">
					<?php wp_nonce_field( 'ploma_connect' ); ?>
					<p>
						<?php submit_button( 'Connect to Ploma', 'primary', 'submit', false ); ?>
						<a class="button" href="<?php echo esc_url( PLOMA_PRICING_URL ); ?>" target="_blank" rel="noopener">See plans</a>
					</p>
				</form>
			</div>
		<?php endif; ?>
		<p>This site checks for new articles every minute and creates them as posts.</p>
		<p>A picture that can't be downloaded (the featured image or one in the article) is skipped; the post is still made.</p>
		<form method="post" action="options.php">
			<?php settings_fields( 'ploma' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="ploma_key">Connection key</label></th>
					<td><input id="ploma_key" name="<?php echo esc_attr( PLOMA_OPT_KEY ); ?>" type="password" class="regular-text" autocomplete="off" value="<?php echo esc_attr( get_option( PLOMA_OPT_KEY, '' ) ); ?>">
						<p class="description">Filled in by Connect to Ploma. You can also paste one from Ploma: Settings &rarr; Publish to &rarr; WordPress.</p></td>
				</tr>
				<?php if ( ! defined( 'PLOMA_SERVER_URL' ) ) : ?>
				<tr>
					<th scope="row"><label for="ploma_server">Ploma AI address</label></th>
					<td><input id="ploma_server" name="<?php echo esc_attr( PLOMA_OPT_SERVER ); ?>" type="url" class="regular-text" value="<?php echo esc_attr( ploma_server_url() ); ?>">
						<p class="description">Leave it as https://write.ploma.in unless Ploma's team gives you another address.</p></td>
				</tr>
				<?php endif; ?>
				<tr>
					<th scope="row">Show in the post</th>
					<td>
						<input type="hidden" name="<?php echo esc_attr( PLOMA_OPT_SHOW_TAKEAWAYS ); ?>" value="0">
						<label><input type="checkbox" name="<?php echo esc_attr( PLOMA_OPT_SHOW_TAKEAWAYS ); ?>" value="1" <?php checked( ploma_option_on( PLOMA_OPT_SHOW_TAKEAWAYS ) ); ?>> A key takeaways box at the top</label><br>
						<input type="hidden" name="<?php echo esc_attr( PLOMA_OPT_SHOW_FAQS ); ?>" value="0">
						<label><input type="checkbox" name="<?php echo esc_attr( PLOMA_OPT_SHOW_FAQS ); ?>" value="1" <?php checked( ploma_option_on( PLOMA_OPT_SHOW_FAQS ) ); ?>> The FAQ section, when Ploma AI sends it separately</label>
						<p class="description">Either way they are kept with the post as <code>ploma_takeaways</code> and <code>ploma_faqs</code> (and in ACF fields named takeaways or faqs), for a theme that shows them its own way. What Ploma AI sends is set in Ploma AI: Settings &rarr; What each post includes.</p>
					</td>
				</tr>
			</table>
			<?php submit_button( 'Save' ); ?>
		</form>

		<h2>Status</h2>
		<?php if ( $status ) : ?>
			<p style="color:<?php echo esc_attr( $status['ok'] ? '#1a7f37' : '#b32d2e' ); ?>">
				<?php echo esc_html( $status['message'] ); ?>
				<em>(<?php echo esc_html( human_time_diff( $status['time'] ) ); ?> ago)</em>
			</p>
		<?php else : ?>
			<p>Hasn't checked yet.</p>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="ploma_sync_now">
			<?php wp_nonce_field( 'ploma_sync_now' ); ?>
			<?php submit_button( 'Check now', 'secondary', 'submit', false ); ?>
		</form>
	</div>
	<?php
}
