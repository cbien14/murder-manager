<?php
namespace MurderManager\Tests\Integration;

use MurderManager\Discord\Importer;
use MurderManager\Discord\MessageParser;
use MurderManager\Discord\OAuth;
use MurderManager\Discord\Publisher;
use MurderManager\Mj\Actions;
use MurderManager\PostTypes\Partie;
use MurderManager\Recruitment\Repository;
use MurderManager\Roles;
use MurderManager\Settings;
use MurderManager\Tests\TestCase;

class DiscordTest extends TestCase {

	/** @var array<int,array{method:string,url:string,body:mixed}> */
	private array $calls = array();

	/** @var callable(string,string,array):array réponse simulée [code, corps] */
	private $responder;

	public function set_up(): void {
		parent::set_up();
		update_option( 'timezone_string', 'Europe/Paris' );
		Settings::set( 'discord_bot_token', 'test-token' );
		Settings::set( 'discord_client_id', '111' );
		Settings::set( 'discord_client_secret', 'secret' );
		Settings::set( 'discord_announce_channel', '555' );
		Settings::set( 'discord_publish_enabled', 1 );
		Settings::set( 'discord_import_enabled', 1 );
		Settings::set( 'discord_signup_emoji', '✅' );
		$this->calls     = array();
		$this->responder = static fn() => array( 200, array() );
		add_filter( 'pre_http_request', array( $this, 'fake_http' ), 10, 3 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'fake_http' ), 10 );
		parent::tear_down();
	}

	public function fake_http( $pre, array $args, string $url ) {
		$this->calls[]   = array( 'method' => $args['method'] ?? 'GET', 'url' => $url, 'body' => $args['body'] ?? null );
		[ $code, $body ] = ( $this->responder )( $args['method'] ?? 'GET', $url, $args );
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( $body ),
			'response' => array( 'code' => $code, 'message' => '' ),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/* ---------- MessageParser ---------- */

	public function test_parser_french_dates_place_and_players(): void {
		$posted = strtotime( '2026-01-10 12:00:00 Europe/Paris' );
		$r      = MessageParser::parse( "**🔪 Murder au manoir**\nSamedi 14 mars à 19h30\n📍 Lieu : chez Morgane\n8 places dispo !", $posted );
		$this->assertSame( 'Murder au manoir', $r['titre'] );
		$this->assertSame( array( '2026-03-14 19:30:00' ), $r['dates'] );
		$this->assertSame( 'chez Morgane', $r['lieu'] );
		$this->assertSame( 8, $r['places'] );
		$this->assertTrue( $r['est_annonce'] );
	}

	public function test_parser_inclusive_player_count(): void {
		foreach ( array( '6 joueureuses', '6 joueur·euses', '6 joueur·ses', '6 participant·es' ) as $texte ) {
			$r = MessageParser::parse( "Murder samedi 14 mars à 20h, il faut $texte", strtotime( '2026-01-10 12:00:00 Europe/Paris' ) );
			$this->assertSame( 6, $r['places'], $texte );
		}
	}

	public function test_parser_numeric_dates_and_year_rollover(): void {
		$posted = strtotime( '2026-12-20 12:00:00 Europe/Paris' );
		$r      = MessageParser::parse( 'Partie le 21/02 ou le 28/02/27 vers 20h, il faut 6 joueurs', $posted );
		$this->assertSame( array( '2027-02-21 20:00:00', '2027-02-28 20:00:00' ), $r['dates'] );
		$this->assertSame( 6, $r['places'] );
	}

	public function test_parser_discord_timestamp(): void {
		$ts = strtotime( '2026-05-02 18:00:00 UTC' );
		$r  = MessageParser::parse( "Session murder <t:$ts:F> !", time() );
		$this->assertSame( array( wp_date( 'Y-m-d H:i:00', $ts ) ), $r['dates'] );
	}

	public function test_parser_ignores_chat_and_matches_scenario(): void {
		$this->assertFalse( MessageParser::parse( 'Quelqu\'un a vu mes clés ?', time() )['est_annonce'] );
		[ $sid ] = $this->make_scenario();
		wp_update_post( array( 'ID' => $sid, 'post_title' => 'Le Bal des Ombres' ) );
		$r = MessageParser::parse( 'On refait le bal des ombres le 3 juin ?', time() );
		$this->assertSame( $sid, $r['scenario_id'] );
		$this->assertTrue( $r['est_annonce'] );
	}

	/* ---------- Publisher ---------- */

	public function test_annonce_caracteres_et_places_apres_inscriptions(): void {
		[ $pid, $dates ] = $this->make_partie( array( 'places' => 2 ) );
		wp_update_post( array( 'ID' => $pid, 'post_title' => "L'affaire \"Dupont\" & co -- 2" ) );
		$this->responder = static fn( $m ) => array( 200, 'POST' === $m ? array( 'id' => '777' ) : array() );
		Publisher::sync( $pid );
		$embed = json_decode( $this->calls[0]['body'], true )['embeds'][0];
		$this->assertStringStartsWith( "L’affaire “Dupont” & co — 2", $embed['title'], 'pas d\'entités HTML' );
		$this->assertStringNotContainsString( '&', str_replace( ' & ', '', $embed['title'] ) );
		$this->assertStringNotContainsString( '&#', json_decode( $this->calls[2]['body'], true )['name'], 'nom du fil' );

		$places = static function ( array $calls ): string {
			foreach ( json_decode( end( $calls )['body'], true )['embeds'][0]['fields'] as $f ) {
				if ( 'Places' === $f['name'] ) {
					return $f['value'];
				}
			}
			return '';
		};
		Partie::set_statut( $pid, Partie::STATUT_CASTING );
		$u   = $this->make_joueur();
		$cid = \MurderManager\Recruitment\Service::add_player( $pid, $u, true );
		$this->calls = array();
		Publisher::sync( $pid );
		$this->assertSame( '1 / 2 disponibles', $places( $this->calls ), 'places restantes même inscriptions fermées' );
		\MurderManager\Recruitment\Service::add_player( $pid, $this->make_joueur(), true );
		$this->calls = array();
		Publisher::sync( $pid );
		$this->assertSame( 'Complet (2)', $places( $this->calls ) );
	}

	/** L'annonce suit les changements de places, de réglages, de co-MJ, les désistements et le scénario. */
	public function test_annonce_remise_a_jour(): void {
		[ $pid, $dates ] = $this->make_partie( array( 'places' => 3 ) );
		update_post_meta( $pid, 'discord_message_id', '777' );
		$mj       = (int) get_post_field( 'post_author', $pid );
		$prevue   = static fn() => (bool) wp_next_scheduled( Publisher::HOOK, array( $pid ) );
		$vider    = static fn() => wp_clear_scheduled_hook( Publisher::HOOK, array( $pid ) );
		$sid      = Partie::scenario_id( $pid );
		$vider();

		$r = \MurderManager\Organisation\Parties::save( $pid, $mj, array( 'scenario_id' => $sid, 'places_max' => '5' ), array_map( static fn( $d ) => array( 'id' => $d->id, 'debut' => $d->debut ), Partie::dates( $pid ) ) );
		$this->assertSame( $pid, $r );
		$this->assertSame( 5, Partie::places_max( $pid ) );
		$this->assertTrue( $prevue(), 'places modifiées sur le site' );
		$vider();

		$u = $this->make_joueur();
		\MurderManager\Recruitment\Service::apply( $pid, $u, array( $dates[0] => 'oui' ) );
		\MurderManager\Recruitment\Service::set_status( (int) Repository::find( $pid, $u )->id, Repository::STATUT_RETENU );
		$vider();
		\MurderManager\Recruitment\Service::withdraw( $pid, $u );
		$this->assertTrue( $prevue(), 'désistement : une place se libère' );
		$vider();

		wp_update_post( array( 'ID' => $sid, 'post_title' => 'Nouveau titre' ) );
		$this->assertTrue( $prevue(), 'scénario modifié' );
		$vider();

		wp_update_post( array( 'ID' => $pid, 'post_content' => 'Modifiée dans l\'admin' ) );
		$this->assertTrue( $prevue(), 'partie modifiée dans l\'admin' );
		$vider();

		Settings::set( 'discord_publish_enabled', 0 );
		wp_update_post( array( 'ID' => $pid, 'post_content' => 'Encore' ) );
		$this->assertFalse( $prevue(), 'publication désactivée' );
	}

	public function test_publish_then_edit_announcement(): void {
		[ $pid ]         = $this->make_partie();
		$this->responder = static fn( $m ) => array( 200, 'POST' === $m ? array( 'id' => '777' ) : array() );

		$this->assertTrue( Publisher::sync( $pid ) );
		$this->assertSame( '777', get_post_meta( $pid, 'discord_message_id', true ) );
		$this->assertSame( 'POST', $this->calls[0]['method'] );
		$this->assertStringContainsString( '/channels/555/messages', $this->calls[0]['url'] );
		$body = json_decode( $this->calls[0]['body'], true );
		$this->assertSame( get_permalink( $pid ), $body['embeds'][0]['url'] );
		$this->assertStringContainsString( '<t:', wp_json_encode( $body['embeds'][0]['fields'] ) );
		$this->assertSame( 'PUT', $this->calls[1]['method'], 'réaction ajoutée' );
		$this->assertSame( 'POST', $this->calls[2]['method'], 'fil ouvert' );
		$this->assertStringContainsString( '/channels/555/messages/777/threads', $this->calls[2]['url'] );
		$this->assertSame( get_the_title( $pid ), json_decode( $this->calls[2]['body'], true )['name'] );
		$this->assertSame( '777', get_post_meta( $pid, 'discord_thread_id', true ) );

		$this->calls = array();
		Publisher::sync( $pid );
		$this->assertCount( 1, $this->calls, 'pas de second fil' );
		$this->assertSame( 'PATCH', $this->calls[0]['method'] );
		$this->assertStringContainsString( '/messages/777', $this->calls[0]['url'] );
	}

	public function test_thread_failure_does_not_block_and_is_retried(): void {
		[ $pid ]         = $this->make_partie();
		$this->responder = static function ( $m, $url ) {
			if ( str_contains( $url, '/threads' ) ) {
				return array( 403, array( 'message' => 'Missing Permissions', 'code' => 50013 ) );
			}
			return array( 200, 'POST' === $m ? array( 'id' => '888' ) : array() );
		};
		$this->assertTrue( Publisher::sync( $pid ), 'annonce publiée malgré le fil raté' );
		$this->assertSame( '888', get_post_meta( $pid, 'discord_message_id', true ) );
		$this->assertSame( '', get_post_meta( $pid, 'discord_thread_id', true ) );

		// Le fil existe déjà (ouvert à la main entre-temps) : on le reprend.
		$this->responder = static fn( $m, $url ) => str_contains( $url, '/threads' )
			? array( 400, array( 'message' => 'A thread has already been created for this message', 'code' => 160004 ) )
			: array( 200, array() );
		$this->calls     = array();
		$this->assertTrue( Publisher::sync( $pid ) );
		$this->assertStringContainsString( '/messages/888/threads', $this->calls[1]['url'] );
		$this->assertSame( '888', get_post_meta( $pid, 'discord_thread_id', true ) );

		// Partie finie sans fil : pas de rattrapage.
		[ $p2 ] = $this->make_partie( array( 'statut' => Partie::STATUT_JOUEE ) );
		update_post_meta( $p2, 'discord_message_id', '999' );
		$this->calls = array();
		Publisher::sync( $p2 );
		$this->assertCount( 1, $this->calls );
	}

	public function test_queue_only_for_open_calls(): void {
		[ $pid ] = $this->make_partie( array( 'statut' => Partie::STATUT_BROUILLON ) );
		Publisher::queue( $pid );
		$this->assertFalse( wp_next_scheduled( Publisher::HOOK, array( $pid ) ) );
		Partie::set_statut( $pid, Partie::STATUT_APPEL );
		$this->assertNotFalse( wp_next_scheduled( Publisher::HOOK, array( $pid ) ) );
	}

	/* ---------- Importer ---------- */

	private function discord_message( string $id, string $content, string $author = '42', bool $bot = false ): array {
		return array(
			'id'        => $id,
			'content'   => $content,
			'timestamp' => gmdate( 'c' ),
			'author'    => array( 'id' => $author, 'username' => 'auteur', 'bot' => $bot ),
		);
	}

	public function test_import_channel_stores_only_announcements_once(): void {
		$messages        = array(
			$this->discord_message( '1300000000000000003', 'Murder le 12/09 à 20h, 7 places' ),
			$this->discord_message( '1300000000000000002', 'trop bien la soirée hier' ),
			$this->discord_message( '1300000000000000001', 'Nouvel appel le 01/10', '9', true ),
		);
		$this->responder = static fn() => array( 200, $messages );

		$r = Importer::import_channel( '555' );
		$this->assertSame( 3, $r['messages'] );
		$this->assertSame( 1, $r['annonces'] );
		$this->assertCount( 1, Importer::pending() );
		$this->assertSame( '1300000000000000003', get_option( 'mm_discord_last_555' ) );

		Importer::import_channel( '555', time() - DAY_IN_SECONDS );
		$this->assertCount( 1, Importer::pending(), 'pas de doublon' );
	}

	public function test_import_coupe_garde_sa_progression(): void {
		$base            = 1300000000000000000;
		$paquet          = array_map( fn( $i ) => $this->discord_message( (string) ( $base + $i ), 'bavardage ' . $i ), range( 100, 1 ) );
		$appels          = 0;
		$this->responder = static function () use ( &$appels, $paquet ) {
			return 1 === ++$appels ? array( 200, $paquet ) : array( 500, array( 'message' => 'panne' ) );
		};

		$this->assertWPError( Importer::import_channel( '555', time() - DAY_IN_SECONDS ) );
		$this->assertSame( (string) ( $base + 100 ), get_option( 'mm_discord_last_555' ), 'le premier paquet reste lu' );

		$this->responder = static fn() => array( 200, array() );
		Importer::import_channel( '555' );
		$this->assertStringContainsString( 'after=' . ( $base + 100 ), end( $this->calls )['url'], 'reprise après le dernier message lu' );
	}

	public function test_annonces_paginees_et_ignorees_en_lot(): void {
		$mj = $this->make_mj();
		update_user_meta( $mj, 'mm_discord_id', '42' );
		$sans_discord = $this->make_mj();
		$admin        = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$base         = 1300000000000000000;
		for ( $i = 1; $i <= 25; $i++ ) {
			$msg              = $this->discord_message( (string) ( $base + $i ), "Murder le 12/09 à 20h, $i places" );
			$msg['timestamp'] = gmdate( 'c', strtotime( '2026-01-01 12:00:00 UTC' ) + $i * DAY_IN_SECONDS );
			Importer::store_message( '555', $msg );
		}
		for ( $i = 1; $i <= 3; $i++ ) {
			Importer::store_message( '555', $this->discord_message( (string) ( $base + 100 + $i ), 'Murder le 12/09 à 20h', '77' ) );
		}

		$this->assertSame( 28, Importer::count_pending() );
		$this->assertCount( 8, Importer::pending( null, 20, 20 ), 'deuxième page' );
		$this->assertSame( 25, Importer::count_pending_for( $mj ), 'seulement ses annonces' );
		$this->assertCount( 20, Importer::pending_for( $mj, Importer::PAR_PAGE ) );
		$this->assertSame( 0, Importer::count_pending_for( $sans_discord ) );
		$this->assertSame( 28, Importer::count_pending_for( $admin ) );

		$this->assertSame( 0, Importer::ignore_all( $sans_discord ), 'compte Discord non relié : rien' );
		$this->assertNull( Importer::date_avant( 'n\'importe quoi' ) );
		$this->assertSame( 9, Importer::ignore_all( $mj, Importer::date_avant( '2026-01-11' ) ), 'postées avant le 11 janvier' );
		$this->assertSame( 19, Importer::count_pending() );
		$this->assertSame( 16, Importer::ignore_all( $mj ), 'toutes les siennes' );
		$this->assertSame( 3, Importer::count_pending(), 'celles des autres restent' );

		$_POST = array( 'avant' => '' );
		[ $ok, $message ] = \MurderManager\Mj\Actions::run( 'import_ignorer_tout', 0, $admin );
		$_POST = array();
		$this->assertTrue( $ok );
		$this->assertSame( '3 annonce(s) ignorée(s).', $message );
		$this->assertSame( 0, Importer::count_pending() );
	}

	public function test_convert_import_and_sync_reactions(): void {
		$mj = $this->make_mj();
		update_user_meta( $mj, 'mm_discord_id', '42' );
		$linked = $this->make_joueur();
		update_user_meta( $linked, 'mm_discord_id', '1001' );
		[ $sid ] = $this->make_scenario();

		Importer::store_message( '555', $this->discord_message( '1400000000000000001', 'Murder le 12/09 à 20h, 7 places' ) );
		$import = Importer::pending()[0];

		$reactions       = array(
			array( 'id' => '1001', 'username' => 'lie' ),
			array( 'id' => '2002', 'username' => 'inconnu', 'global_name' => 'Inconnu·e' ),
			array( 'id' => '42', 'username' => 'mj' ),
			array( 'id' => '9', 'username' => 'bot', 'bot' => true ),
		);
		$this->responder = static function ( $m, $url ) use ( &$reactions ) {
			return array( 200, false !== strpos( $url, '/reactions/' ) ? $reactions : array() );
		};

		$future = wp_date( 'Y-m-d H:i:s', time() + 10 * DAY_IN_SECONDS );
		$pid    = Importer::convert( (int) $import->id, array( 'scenario_id' => $sid, 'dates' => array( $future ), 'places' => 7 ) );
		$this->assertIsInt( $pid );
		$this->assertSame( $mj, (int) get_post( $pid )->post_author, 'auteur Discord relié → MJ' );
		$this->assertSame( Partie::STATUT_APPEL, Partie::statut( $pid ) );
		$this->assertSame( 'discord', get_post_meta( $pid, 'source', true ) );
		$this->assertNotNull( Partie::date_retenue( $pid ), 'une seule date = date fixée' );
		$this->assertCount( 0, Importer::pending() );

		$cands = Repository::for_partie( $pid );
		$this->assertCount( 2, $cands, 'MJ et bot exclus' );
		$this->assertSame( $linked, (int) Repository::find( $pid, $linked )->user_id );
		$orphan = Repository::find_by_discord( $pid, '2002' );
		$this->assertNull( $orphan->user_id );
		$this->assertSame( 'Inconnu·e', $orphan->discord_nom );

		// Réaction retirée → candidature Discord retirée.
		$reactions = array( array( 'id' => '1001', 'username' => 'lie' ) );
		$errors    = array();
		Importer::sync_partie_reactions( $pid, $errors );
		$this->assertSame( Repository::STATUT_DESISTE, Repository::find_by_discord( $pid, '2002' )->statut );
		$this->assertSame( Repository::STATUT_CANDIDAT, Repository::find( $pid, $linked )->statut );
	}

	public function test_convert_past_message_goes_to_history(): void {
		[ $sid ]  = $this->make_scenario();
		$linked   = $this->make_joueur();
		update_user_meta( $linked, 'mm_discord_id', '1001' );
		Importer::store_message( '555', $this->discord_message( '1500000000000000001', 'Murder le 12/01 à 20h' ) );
		$this->responder = static fn( $m, $url ) => array( 200, false !== strpos( $url, '/reactions/' ) ? array( array( 'id' => '1001', 'username' => 'x' ) ) : array() );

		$past = wp_date( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		$pid  = Importer::convert( (int) Importer::pending()[0]->id, array( 'scenario_id' => $sid, 'dates' => array( $past ) ) );
		$this->assertSame( Partie::STATUT_JOUEE, Partie::statut( $pid ) );
		$this->assertSame( Repository::STATUT_RETENU, Repository::find( $pid, $linked )->statut );
		$this->assertCount( 1, \MurderManager\Front\Espace::parties_of( $linked )['historique'] );
	}

	public function test_annonce_non_adherent_ne_devient_pas_partie_a_venir(): void {
		Settings::set( 'proposer_partie', 'adherents' );
		$mj = $this->make_mj(); // Membre non adhérent·e.
		update_user_meta( $mj, 'mm_discord_id', '42' );
		[ $sid ] = $this->make_scenario();
		$this->responder = static fn() => array( 200, array() );
		Importer::store_message( '555', $this->discord_message( '1600000000000000001', 'Murder le 12/09 à 20h' ) );
		Importer::store_message( '555', $this->discord_message( '1600000000000000002', 'Murder le 12/01 à 20h' ) );
		$ids   = array_column( Importer::pending(), 'id', 'message_id' );
		$futur = (int) $ids['1600000000000000001'];
		$passe = (int) $ids['1600000000000000002'];

		// Ni par l'admin (MJ = auteur·ice par défaut), ni par le membre lui-même.
		$r = Importer::convert( $futur, array( 'scenario_id' => $sid, 'dates' => array( wp_date( 'Y-m-d H:i:s', time() + 10 * DAY_IN_SECONDS ) ) ) );
		$this->assertWPError( $r );
		$this->assertStringContainsString( 'adhérent·es', $r->get_error_message() );
		[ $ok, $message ] = Actions::run( 'import_convertir', $futur, $mj );
		$this->assertWPError( $ok );
		$this->assertSame( 'Seul·es les adhérent·es peuvent proposer une partie.', $ok->get_error_message() );
		$this->assertCount( 2, Importer::pending() );

		// Partie déjà jouée : importée pour l'historique, avec son auteur·ice.
		$pid = Importer::convert( $passe, array( 'scenario_id' => $sid, 'dates' => array( wp_date( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) ) );
		$this->assertIsInt( $pid );
		$this->assertSame( $mj, (int) get_post( $pid )->post_author );

		// Adhérent·e : la partie à venir passe.
		get_userdata( $mj )->add_role( Roles::ROLE_ADHERENT );
		$this->assertIsInt( Importer::convert( $futur, array( 'scenario_id' => $sid, 'dates' => array( wp_date( 'Y-m-d H:i:s', time() + 10 * DAY_IN_SECONDS ) ) ) ) );
	}

	/* ---------- OAuth ---------- */

	public function test_oauth_creates_links_and_attaches(): void {
		[ $pid ] = $this->make_partie();
		Repository::insert( array( 'partie_id' => $pid, 'discord_id' => '3003', 'discord_nom' => 'nouveau', 'source' => 'discord' ) );

		$uid = OAuth::resolve_user( array( 'id' => '3003', 'username' => 'nouveau', 'global_name' => 'Nouvelle Joueuse', 'email' => 'n@example.org', 'verified' => true ), 0, true );
		$this->assertIsInt( $uid );
		$this->assertSame( 'Nouvelle Joueuse', get_userdata( $uid )->display_name );
		$this->assertSame( $uid, (int) Repository::find_by_discord( $pid, '3003' )->user_id, 'candidature Discord rattachée' );

		// Reconnexion : même compte.
		$this->assertSame( $uid, OAuth::resolve_user( array( 'id' => '3003', 'username' => 'nouveau' ) ) );

		// Email vérifié correspondant à un compte existant : on relie.
		$existing = self::factory()->user->create( array( 'user_email' => 'deja@example.org' ) );
		$this->assertSame( $existing, OAuth::resolve_user( array( 'id' => '4004', 'username' => 'deja', 'email' => 'deja@example.org', 'verified' => true ) ) );

		// Liaison refusée si le compte Discord appartient déjà à quelqu'un d'autre.
		$other = $this->make_joueur();
		$this->assertWPError( OAuth::resolve_user( array( 'id' => '3003', 'username' => 'nouveau' ), $other ) );
	}

	/** S2 : la création de compte par Discord suit le réglage (membres du serveur par défaut). */
	public function test_oauth_creation_de_compte_selon_reglage(): void {
		$me = static fn( string $id ) => array( 'id' => $id, 'username' => 'inconnu' . $id );
		$this->assertWPError( OAuth::resolve_user( $me( '7001' ) ), 'hors du serveur : refusé par défaut' );
		$this->assertIsInt( OAuth::resolve_user( $me( '7002' ), 0, true ), 'membre du serveur : accepté' );
		Settings::set( 'discord_inscription', 'jamais' );
		$this->assertWPError( OAuth::resolve_user( $me( '7003' ), 0, true ) );
		$this->assertIsInt( OAuth::resolve_user( $me( '7002' ) ), 'un compte déjà relié se reconnecte toujours' );
		Settings::set( 'discord_inscription', 'tous' );
		$this->assertIsInt( OAuth::resolve_user( $me( '7004' ) ) );
	}

	/** S3 : pas de rattachement automatique par e-mail à un compte qui a des droits d'édition ou d'administration. */
	public function test_oauth_pas_de_rattachement_admin_par_email(): void {
		foreach ( array( 'administrator', 'editor' ) as $i => $role ) {
			$uid = self::factory()->user->create( array( 'role' => $role, 'user_email' => "chef$i@example.org" ) );
			$this->assertWPError( OAuth::resolve_user( array( 'id' => "800$i", 'username' => 'x', 'email' => "chef$i@example.org", 'verified' => true ), 0, true ) );
			$this->assertSame( '', get_user_meta( $uid, 'mm_discord_id', true ) );
			// Relier depuis son propre profil reste possible.
			$this->assertSame( $uid, OAuth::resolve_user( array( 'id' => "800$i", 'username' => 'x' ), $uid ) );
		}
		// E-mail non vérifié chez Discord : jamais de rattachement.
		$joueur = self::factory()->user->create( array( 'user_email' => 'nv@example.org' ) );
		$this->assertNotSame( $joueur, OAuth::resolve_user( array( 'id' => '8100', 'username' => 'nv', 'email' => 'nv@example.org' ), 0, true ) );
	}

	/** S1 : le retour de Discord doit arriver dans le navigateur qui a démarré la connexion. */
	public function test_oauth_state_lie_au_navigateur(): void {
		$data = array( 'navigateur' => wp_hash( 'cookie-du-navigateur' ) );
		$this->assertTrue( OAuth::meme_navigateur( $data, 'cookie-du-navigateur' ) );
		$this->assertFalse( OAuth::meme_navigateur( $data, '' ), 'lien de retour ouvert dans un autre navigateur' );
		$this->assertFalse( OAuth::meme_navigateur( $data, 'autre-cookie' ) );
		$this->assertFalse( OAuth::meme_navigateur( array(), 'cookie-du-navigateur' ), 'ancienne session sans empreinte' );
	}

	public function test_oauth_code_refuse_hors_serveur(): void {
		Settings::set( 'discord_guild_id', '888' );
		$this->responder = static function ( $m, $url ) {
			if ( false !== strpos( $url, '/oauth2/token' ) ) {
				return array( 200, array( 'access_token' => 'user-token' ) );
			}
			if ( false !== strpos( $url, '/guilds/888/member' ) ) {
				return array( 404, array( 'message' => 'Unknown Guild', 'code' => 10004 ) );
			}
			return array( 200, array( 'id' => '6006', 'username' => 'etranger' ) );
		};
		$this->assertWPError( OAuth::handle_code( 'abc' ) );
		$this->assertSame( array(), get_users( array( 'meta_key' => 'mm_discord_id', 'meta_value' => '6006' ) ) );
	}

	public function test_oauth_full_code_exchange_with_member_role(): void {
		Settings::set( 'discord_guild_id', '888' );
		Settings::set( 'discord_adherent_role_id', 'role-adh' );
		$this->responder = static function ( $m, $url ) {
			if ( false !== strpos( $url, '/oauth2/token' ) ) {
				return array( 200, array( 'access_token' => 'user-token' ) );
			}
			if ( false !== strpos( $url, '/guilds/888/member' ) ) {
				return array( 200, array( 'roles' => array( 'role-adh' ) ) );
			}
			return array( 200, array( 'id' => '5005', 'username' => 'membre' ) );
		};
		$uid = OAuth::handle_code( 'abc' );
		$this->assertIsInt( $uid );
		$this->assertTrue( \MurderManager\Membership::is_adherent( $uid ) );
		$this->assertNotNull( $this->find_call( '/oauth2/token' ) );
		$this->assertNotNull( $this->find_call( '/users/@me/guilds/888/member' ) );
		$this->assertSame( '5005', get_user_meta( $uid, 'mm_discord_id', true ) );
	}

	private function find_call( string $needle ): ?array {
		foreach ( $this->calls as $c ) {
			if ( false !== strpos( $c['url'], $needle ) ) {
				return $c;
			}
		}
		return null;
	}

	public function test_delier_discord(): void {
		[ $pid ] = $this->make_partie();
		$joueur  = $this->make_joueur( false );
		update_user_meta( $joueur, 'mm_discord_id', '42' );
		update_user_meta( $joueur, 'mm_discord_username', 'jo' );
		get_userdata( $joueur )->add_role( Roles::ROLE_ADHERENT );
		update_user_meta( $joueur, 'mm_adherent_via_discord', 1 );
		$cid = Repository::insert( array( 'partie_id' => $pid, 'user_id' => $joueur, 'discord_id' => '42' ) );

		$autre = $this->make_joueur();
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertTrue( OAuth::peut_delier( $joueur, $joueur ) );
		$this->assertFalse( OAuth::peut_delier( $autre, $joueur ) );
		$this->assertTrue( OAuth::peut_delier( $admin, $joueur ) );
		$this->assertNull( OAuth::blocage_delier( $joueur ) );

		OAuth::delier( $joueur );
		$this->assertSame( '', get_user_meta( $joueur, 'mm_discord_id', true ) );
		$this->assertSame( '', get_user_meta( $joueur, 'mm_discord_username', true ) );
		$this->assertNotContains( Roles::ROLE_ADHERENT, get_userdata( $joueur )->roles );
		$this->assertSame( $joueur, (int) Repository::get( $cid )->user_id ); // L'historique reste.

		// Adhérent·e par un autre biais : le rôle est conservé.
		$adh = $this->make_joueur( true );
		update_user_meta( $adh, 'mm_discord_id', '43' );
		OAuth::delier( $adh );
		$this->assertContains( Roles::ROLE_ADHERENT, get_userdata( $adh )->roles );

		// Compte créé par Discord sans e-mail : le déliage le priverait de connexion.
		$sans = self::factory()->user->create( array( 'user_email' => 'jo@discord.invalid' ) );
		$this->assertInstanceOf( \WP_Error::class, OAuth::blocage_delier( $sans ) );
	}
}
