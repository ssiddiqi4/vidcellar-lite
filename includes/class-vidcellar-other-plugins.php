<?php
/**
 * "More from Sidcraft" card: plain links to the author's other free plugins on WordPress.org and to Canvasly Web Studio.
 * Static text and links only: nothing is fetched, sent or tracked.
 *
 * @package VidCellar
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VidCellar_Other_Plugins {

	/**
	 * The author's plugins, keyed by their WordPress.org slug: name and one line.
	 *
	 * @return array<string,array{0:string,1:string,2?:string}>
	 */
	public static function items() {
		return array(
			'sidcraft-cloud-media-offload'                => array( 'Sidcraft Cloud Media Offload', __( 'Move your media library to cloud storage and serve files from there.', 'vidcellar-lite' ) ),
			'sidcraft-page-builder'                       => array( 'Sidcraft Page Builder', __( 'Visual page builder with units, templates and a site kit.', 'vidcellar-lite' ) ),
			'sidcraft-commerce-for-sidcraft-page-builder' => array( 'Sidcraft Commerce', __( 'An online store for Sidcraft Page Builder: products, cart, checkout and payments.', 'vidcellar-lite' ) ),
			'sidcraft-restaurant-for-sidcraft-commerce'   => array( 'Sidcraft Restaurant', __( 'Menus, ordering and reservations for restaurants, built on Sidcraft Commerce.', 'vidcellar-lite' ) ),
			'vidcellar-lite'                              => array( 'VidCellar', __( 'Manage your videos and show them on your site.', 'vidcellar-lite' ) ),
			'canvasly'                                    => array( 'Canvasly Web Studio', __( 'Websites designed and built with Sidcraft Page Builder.', 'vidcellar-lite' ), 'https://canvasly.pro' ),
		);
	}

	/**
	 * Print the card.
	 *
	 * @param string $self Slug of the plugin showing the card, left out of the list. Empty lists all.
	 * @param bool   $open Show the list open (true) or folded (false).
	 */
	public static function render( $self = '', $open = true ) {
		$items = self::items();
		unset( $items[ $self ] );
		if ( ! $items ) {
			return;
		}
		echo '<div class="card" style="max-width:none;margin-top:20px;padding:0 16px 14px">';
		echo '<details' . ( $open ? ' open' : '' ) . '><summary style="cursor:pointer;font-size:14px;font-weight:600;padding:12px 0">' . esc_html__( 'More from Sidcraft', 'vidcellar-lite' ) . '</summary>';
		echo '<p class="description" style="margin:0 0 12px">' . esc_html__( 'Free plugins on WordPress.org and the web design studio behind them.', 'vidcellar-lite' ) . '</p>';
		echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:12px">';
		foreach ( $items as $slug => $item ) {
			echo '<a href="' . esc_url( isset( $item[2] ) ? $item[2] : 'https://wordpress.org/plugins/' . $slug ) . '" target="_blank" rel="noopener noreferrer" style="display:block;border:1px solid #dcdcde;border-radius:6px;padding:12px;text-decoration:none;background:#fff">';
			echo '<strong style="display:block;color:#1d2327">' . esc_html( $item[0] ) . '</strong>';
			echo '<span style="display:block;color:#50575e;margin:4px 0 8px">' . esc_html( $item[1] ) . '</span>';
			echo '<span style="color:#2271b1">' . esc_html( isset( $item[2] ) ? __( 'Visit canvasly.pro', 'vidcellar-lite' ) : __( 'View on WordPress.org', 'vidcellar-lite' ) ) . ' &rarr;</span>';
			echo '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'vidcellar-lite' ) . '</span></a>';
		}
		echo '</div></details>';
		echo '</div>';
	}
}
