<?php
namespace MurderManager\Tests\Integration;

use MurderManager\PostTypes\Scenario;
use MurderManager\Tests\TestCase;

/** Catalogue public des scénarios : gabarit à blocs avec l'image de chaque scénario. */
class CatalogueTest extends TestCase {

	public function test_gabarit_catalogue_avec_images(): void {
		$tpl = get_block_template( 'murder-manager//archive-' . Scenario::TYPE );
		$this->assertNotNull( $tpl );
		$this->assertStringContainsString( 'wp:post-featured-image', $tpl->content );
		$this->assertStringContainsString( '"postType":"mm_scenario"', $tpl->content );
	}

	public function test_badge_type_sous_le_titre_dans_le_catalogue(): void {
		[ $sid ] = $this->make_scenario();
		$block   = new \WP_Block( array( 'blockName' => 'core/post-title', 'attrs' => array(), 'innerBlocks' => array() ), array( 'postId' => $sid, 'postType' => Scenario::TYPE ) );

		$this->assertSame( '<h2>T</h2>', Scenario::badge_catalogue( '<h2>T</h2>', array(), $block ), 'hors catalogue : inchangé' );
		$this->go_to( get_post_type_archive_link( Scenario::TYPE ) );
		$this->assertStringContainsString( 'mm-badge-type', Scenario::badge_catalogue( '<h2>T</h2>', array(), $block ) );
	}

	public function test_scenario_vide_partiel_complet(): void {
		$vide = self::factory()->post->create( array( 'post_type' => Scenario::TYPE, 'post_title' => 'Vide', 'post_content' => '', 'post_excerpt' => '' ) );
		$html = Scenario::page_html( $vide, '' );
		$this->assertSame( '', Scenario::infos_html( $vide ) );
		$this->assertStringNotContainsString( '<dl', $html, 'pas de fiche vide' );
		$this->assertStringContainsString( 'La présentation de ce scénario arrive bientôt.', $html );
		$this->assertStringContainsString( 'mm-badge-type', $html );

		// Partiel : seulement le max et un résumé, pas de description.
		$partiel = self::factory()->post->create( array( 'post_type' => Scenario::TYPE, 'post_title' => 'Partiel', 'post_content' => '', 'post_excerpt' => 'Un manoir, une tempête.' ) );
		update_post_meta( $partiel, 'joueurs_max', 10 );
		$html = Scenario::page_html( $partiel, '' );
		$this->assertStringContainsString( '<dt>Joueureuses</dt><dd>jusqu&#039;à 10</dd>', $html );
		$this->assertStringNotContainsString( 'Durée', $html );
		$this->assertStringNotContainsString( 'Auteur', $html );
		$this->assertStringContainsString( 'Un manoir, une tempête.', $html );
		$this->assertStringNotContainsString( 'arrive bientôt', $html );

		// Complet : la description passe avant le résumé.
		$complet = self::factory()->post->create( array( 'post_type' => Scenario::TYPE, 'post_title' => 'Complet', 'post_excerpt' => 'Résumé court' ) );
		foreach ( array( 'joueurs_min' => 6, 'joueurs_max' => 8, 'duree' => '4 h', 'auteur' => 'Collectif' ) as $k => $v ) {
			update_post_meta( $complet, $k, $v );
		}
		$html = Scenario::page_html( $complet, '<p>Longue description</p>' );
		$this->assertStringContainsString( '<dd>6 à 8</dd>', $html );
		$this->assertStringContainsString( '<dd>4 h</dd>', $html );
		$this->assertStringContainsString( '<dd>Collectif</dd>', $html );
		$this->assertStringContainsString( 'Longue description', $html );
		$this->assertStringNotContainsString( 'Résumé court', $html );
		$this->assertSame( '', Scenario::joueurs_label( self::factory()->post->create( array( 'post_type' => Scenario::TYPE ) ) ) );
	}

	public function test_catalogue_image_de_remplacement_et_infos(): void {
		$sid = self::factory()->post->create( array( 'post_type' => Scenario::TYPE, 'post_title' => 'Sans image' ) );
		update_post_meta( $sid, 'joueurs_min', 4 );
		update_post_meta( $sid, 'joueurs_max', 4 );
		$block = new \WP_Block( array( 'blockName' => 'core/post-featured-image', 'attrs' => array(), 'innerBlocks' => array() ), array( 'postId' => $sid, 'postType' => Scenario::TYPE ) );

		$this->assertSame( '', Scenario::image_catalogue( '', array(), $block ), 'hors catalogue : inchangé' );
		$this->go_to( get_post_type_archive_link( Scenario::TYPE ) );
		$this->assertStringContainsString( 'mm-catalogue-sans-image', Scenario::image_catalogue( '', array(), $block ) );
		$this->assertSame( '<img>', Scenario::image_catalogue( '<img>', array(), $block ), 'une vraie image reste' );

		$titre = Scenario::badge_catalogue( '<h2>T</h2>', array(), $block );
		$this->assertStringContainsString( '4 joueureuses', $titre );
		$this->assertStringNotContainsString( ' · ', $titre, 'pas de durée : pas de séparateur' );
	}
}
