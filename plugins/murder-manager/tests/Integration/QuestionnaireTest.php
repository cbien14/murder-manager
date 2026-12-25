<?php
namespace MurderManager\Tests\Integration;

use MurderManager\Casting\Service as Casting;
use MurderManager\Forms\FormSchema;
use MurderManager\Forms\Questionnaire;
use MurderManager\Forms\Renderer;
use MurderManager\Front\Espace;
use MurderManager\Front\Pages;
use MurderManager\Front\PartieView;
use MurderManager\PostTypes\Partie;
use MurderManager\Recruitment\Repository;
use MurderManager\Recruitment\Service;
use MurderManager\Tests\TestCase;

class QuestionnaireTest extends TestCase {

	private function reponses( array $persos ): array {
		return array(
			'voeux'      => array( 'choix' => array( $persos[0] ) ),
			'experience' => 'Première fois',
		);
	}

	public function test_candidate_cannot_fill_questionnaire(): void {
		[ $pid, $dates, $persos ] = $this->make_partie();
		$u                        = $this->make_joueur();
		$cid                      = Service::apply( $pid, $u, array( $dates[0] => 'oui' ) );

		$this->assertWPError( Questionnaire::can_fill( $pid, $u ) );
		$this->assertWPError( Questionnaire::save( $pid, $u, $this->reponses( $persos ) ) );
		$this->assertSame( array(), FormSchema::responses( $cid ) );
		$this->assertWPError( Questionnaire::can_fill( $pid, $this->make_joueur() ), 'sans candidature' );
	}

	public function test_selected_player_fills_until_casting_published(): void {
		[ $pid, $dates, $persos ] = $this->make_partie();
		$u                        = $this->make_joueur();
		$cid                      = Service::apply( $pid, $u, array( $dates[0] => 'oui' ) );
		Service::set_status( $cid, Repository::STATUT_RETENU );
		update_post_meta( $pid, 'persos_visibilite', Partie::PERSOS_RETENUS );

		$this->assertTrue( Questionnaire::can_fill( $pid, $u ) );
		$this->assertFalse( Questionnaire::is_filled( $cid ) );
		$this->assertWPError( Questionnaire::save( $pid, $u, array() ), 'champs obligatoires' );
		$this->assertTrue( Questionnaire::save( $pid, $u, $this->reponses( $persos ) ) );
		$this->assertTrue( Questionnaire::is_filled( $cid ) );
		$this->assertSame( array( $persos[0] ), Casting::voeux( $pid, $cid )['choix'] );

		Casting::assign( $pid, array( $cid => $persos[0] ) );
		Casting::publish( $pid );
		$this->assertWPError( Questionnaire::save( $pid, $u, $this->reponses( $persos ) ), 'casting publié' );
	}

	public function test_player_moved_back_to_waitlist_loses_access(): void {
		[ $pid, $dates ] = $this->make_partie();
		$u               = $this->make_joueur();
		$cid             = Service::apply( $pid, $u, array( $dates[0] => 'oui' ) );
		Service::set_status( $cid, Repository::STATUT_RETENU );
		Service::set_status( $cid, Repository::STATUT_ATTENTE );
		$this->assertWPError( Questionnaire::can_fill( $pid, $u ) );
	}

	public function test_played_partie_is_closed(): void {
		[ $pid, $dates ] = $this->make_partie();
		$u               = $this->make_joueur();
		Service::set_status( Service::apply( $pid, $u, array( $dates[0] => 'oui' ) ), Repository::STATUT_RETENU );
		Partie::set_statut( $pid, Partie::STATUT_JOUEE );
		$this->assertWPError( Questionnaire::can_fill( $pid, $u ) );
	}

	private function retenu( int $pid, array $dates ): array {
		$u   = $this->make_joueur();
		$cid = Service::apply( $pid, $u, array( $dates[0] => 'oui' ) );
		Service::set_status( $cid, Repository::STATUT_RETENU );
		return array( $u, $cid );
	}

	public function test_characters_hidden_by_default_everywhere(): void {
		[ $pid, $dates, $persos ] = $this->make_partie();
		[ $u, $cid ]              = $this->retenu( $pid, $dates );
		wp_set_current_user( $u );

		$this->assertSame( Partie::PERSOS_MASQUES, Partie::persos_visibilite( $pid ) );
		$this->assertNotContains( 'voeux', array_column( Questionnaire::schema( $pid ), 'type' ) );
		ob_start();
		Renderer::form( $pid, Repository::get( $cid ), '' );
		$this->assertStringNotContainsString( 'Perso 1', ob_get_clean() );
		$this->assertStringNotContainsString( 'Perso 1', PartieView::render( $pid ) );

		// Les vœux ne sont ni exigés, ni acceptés si on les force.
		$this->assertTrue( Questionnaire::save( $pid, $u, $this->reponses( $persos ) ) );
		$this->assertSame( array(), Casting::voeux( $pid, $cid )['choix'] );
	}

	public function test_mj_choice_of_visibility(): void {
		[ $pid, $dates ] = $this->make_partie();
		[ , $cid ]       = $this->retenu( $pid, $dates );

		update_post_meta( $pid, 'persos_visibilite', Partie::PERSOS_RETENUS );
		ob_start();
		Renderer::form( $pid, Repository::get( $cid ), '' );
		$this->assertStringContainsString( 'Perso 1', ob_get_clean() );
		$this->assertStringNotContainsString( 'Perso 1', PartieView::render( $pid ) );

		update_post_meta( $pid, 'persos_visibilite', Partie::PERSOS_PUBLICS );
		$this->assertStringContainsString( 'Perso 1', PartieView::render( $pid ) );
	}

	public function test_hiding_characters_later_keeps_wishes(): void {
		[ $pid, $dates, $persos ] = $this->make_partie();
		[ $u, $cid ]              = $this->retenu( $pid, $dates );
		update_post_meta( $pid, 'persos_visibilite', Partie::PERSOS_RETENUS );
		Questionnaire::save( $pid, $u, $this->reponses( $persos ) );
		update_post_meta( $pid, 'persos_visibilite', Partie::PERSOS_MASQUES );
		Questionnaire::save( $pid, $u, array( 'experience' => 'Quelques parties' ) );
		$this->assertSame( array( $persos[0] ), Casting::voeux( $pid, $cid )['choix'] );
	}

	public function test_only_wishes_and_hidden_means_nothing_to_fill(): void {
		[ $pid, $dates ] = $this->make_partie();
		[ $u, $cid ]     = $this->retenu( $pid, $dates );
		FormSchema::save( FormSchema::OBJET_PARTIE, $pid, array( array( 'type' => 'voeux', 'label' => 'Vœux' ) ) );
		$this->assertWPError( Questionnaire::can_fill( $pid, $u ) );
		$this->assertTrue( Questionnaire::is_filled( $cid ), 'pas de relance inutile' );
	}

	public function test_distribution_visible_only_if_mj_allows(): void {
		[ $pid, $dates, $persos ] = $this->make_partie();
		[ $u, $a ]                = $this->retenu( $pid, $dates );
		[ , $b ]                  = $this->retenu( $pid, $dates );
		Casting::assign( $pid, array( $a => $persos[0], $b => $persos[1] ) );
		Casting::publish( $pid );
		wp_set_current_user( $u );
		set_query_var( Pages::ENDPOINT, $pid );

		$html = Espace::shortcode();
		$this->assertStringContainsString( 'Perso 1', $html );
		$this->assertStringNotContainsString( 'Perso 2', $html );
		update_post_meta( $pid, 'distribution_visible', 1 );
		$this->assertStringContainsString( 'Perso 2', Espace::shortcode() );
	}

	public function test_characters_not_in_rest_api(): void {
		$this->assertSame( 404, rest_do_request( new \WP_REST_Request( 'GET', '/wp/v2/mm_personnage' ) )->get_status() );
	}

	/** Questionnaire dès la candidature : il fait partie du formulaire, et les MJ voient les réponses avant de sélectionner. */
	public function test_questionnaire_des_la_candidature(): void {
		[ $pid, $dates, $persos ] = $this->make_partie();
		update_post_meta( $pid, 'questionnaire_moment', Partie::QUESTIONNAIRE_CANDIDATURE );
		update_post_meta( $pid, 'persos_visibilite', Partie::PERSOS_RETENUS );
		$u = $this->make_joueur();

		// Vœux réservés aux retenu·es : pas demandés à la candidature.
		$this->assertNotContains( 'voeux', array_column( Questionnaire::schema_candidature( $pid ), 'type' ) );

		// Question obligatoire manquante : la candidature n'est pas enregistrée.
		$this->assertWPError( Questionnaire::candidater( $pid, $u, array( $dates[0] => 'oui' ), '', array() ) );
		$this->assertNull( Repository::find( $pid, $u ) );

		$cid = Questionnaire::candidater( $pid, $u, array( $dates[0] => 'oui' ), '', array( 'experience' => 'Première fois', 'envies' => 'Un rôle discret' ) );
		$this->assertIsInt( $cid );
		$this->assertSame( 'Un rôle discret', FormSchema::responses( $cid )['envies'] );
		$this->assertTrue( Questionnaire::is_filled( $cid ) );
		$this->assertTrue( Questionnaire::can_fill( $pid, $u ), 'modifiable dans Mon espace' );

		// L'onglet Candidatures renvoie vers les réponses, lisibles dans l'onglet Réponses.
		$mj = (int) get_post_field( 'post_author', $pid );
		wp_set_current_user( $mj );
		$vue = \MurderManager\Mj\Router::resolve( $pid . '/candidatures', $mj );
		$this->assertIsArray( $vue );
		$vue = \MurderManager\Front\Templates::render( 'mj/' . $vue[0], $vue[1] );
		$this->assertStringContainsString( 'reponses/#mm-rep-' . $cid, $vue );
		$vue = \MurderManager\Mj\Router::resolve( $pid . '/reponses', $mj );
		$vue = \MurderManager\Front\Templates::render( 'mj/' . $vue[0], $vue[1] );
		$this->assertStringContainsString( 'Un rôle discret', $vue );

		// Retenu·e : les vœux sont maintenant demandés, le questionnaire est à compléter.
		Service::set_status( $cid, Repository::STATUT_RETENU );
		$this->assertFalse( Questionnaire::is_filled( $cid ) );
		// Le formulaire de Mon espace est pré-rempli avec les réponses de la candidature.
		$this->assertTrue( Questionnaire::save( $pid, $u, array( 'voeux' => array( 'choix' => array( $persos[0] ) ) ) + FormSchema::responses( $cid ) ) );
		$this->assertTrue( Questionnaire::is_filled( $cid ) );
		$this->assertSame( 'Un rôle discret', FormSchema::responses( $cid )['envies'], 'réponses de la candidature gardées' );
	}

	/** Par défaut, rien ne change : questionnaire après la sélection. */
	public function test_questionnaire_apres_selection_par_defaut(): void {
		[ $pid, $dates ] = $this->make_partie();
		$u               = $this->make_joueur();
		$this->assertSame( Partie::QUESTIONNAIRE_RETENU, Partie::questionnaire_moment( $pid ) );
		$this->assertSame( array(), Questionnaire::schema_candidature( $pid ) );
		$cid = Questionnaire::candidater( $pid, $u, array( $dates[0] => 'oui' ), '', array( 'experience' => 'Première fois' ) );
		$this->assertIsInt( $cid );
		$this->assertSame( array(), FormSchema::responses( $cid ), 'rien enregistré avant la sélection' );
		$this->assertWPError( Questionnaire::can_fill( $pid, $u ) );
	}
}
