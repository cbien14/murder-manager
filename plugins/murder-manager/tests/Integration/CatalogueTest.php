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
}
