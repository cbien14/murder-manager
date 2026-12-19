<?php
namespace MurderManager\Front;

use MurderManager\PostTypes\Partie;
use MurderManager\Recruitment\Repository;
use MurderManager\Recruitment\Service;
use MurderManager\Roles;

defined( 'ABSPATH' ) || exit;

/**
 * [mm_mon_espace] : parties à venir, candidatures en cours, historique, et page détail d'une partie.
 */
final class Espace {

	public static function register(): void {
		add_shortcode( 'mm_mon_espace', array( self::class, 'shortcode' ) );
		add_action( 'mm_partie_sections', array( self::class, 'partie_section' ), 10, 2 );
	}

	/**
	 * Parties d'un joueur, classées.
	 *
	 * @return array{a_venir:object[],recrutement:object[],historique:object[]} candidatures (avec ->partie_id)
	 */
	public static function parties_of( int $user_id ): array {
		$out = array( 'a_venir' => array(), 'recrutement' => array(), 'historique' => array() );
		foreach ( Repository::for_user( $user_id ) as $c ) {
			$pid = (int) $c->partie_id;
			if ( 'publish' !== get_post_status( $pid ) ) {
				continue;
			}
			$statut = Partie::statut( $pid );
			if ( Partie::STATUT_ANNULEE === $statut ) {
				continue;
			}
			if ( Repository::STATUT_RETENU === $c->statut ) {
				$out[ Partie::STATUT_JOUEE === $statut ? 'historique' : 'a_venir' ][] = $c;
			} elseif ( in_array( $c->statut, array( Repository::STATUT_CANDIDAT, Repository::STATUT_ATTENTE ), true ) && in_array( $statut, Service::STATUTS_CANDIDATURE, true ) ) {
				$out['recrutement'][] = $c;
			}
		}
		$by_date = static fn( $a, $b ) => strcmp( (string) Partie::date_reference( (int) $a->partie_id ), (string) Partie::date_reference( (int) $b->partie_id ) );
		usort( $out['a_venir'], $by_date );
		usort( $out['recrutement'], $by_date );
		usort( $out['historique'], static fn( $a, $b ) => -$by_date( $a, $b ) );
		return $out;
	}

	public static function shortcode(): string {
		wp_enqueue_style( 'mm-front' );
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return Templates::render( 'login', array( 'redirect' => Pages::espace_url() ) );
		}

		$partie_id = absint( get_query_var( Pages::ENDPOINT ) );
		if ( $partie_id ) {
			return self::detail( $user_id, $partie_id );
		}

		$parties = self::parties_of( $user_id );
		$tab     = sanitize_key( $_GET['onglet'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! isset( $parties[ $tab ] ) ) {
			$tab = $parties['a_venir'] || ! $parties['recrutement'] ? 'a_venir' : 'recrutement';
		}
		$scenarios = array_unique( array_map( static fn( $c ) => Partie::scenario_id( (int) $c->partie_id ), $parties['historique'] ) );

		return Templates::render(
			'espace',
			array(
				'user_id'   => $user_id,
				'parties'   => $parties,
				'tab'       => $tab,
				'nb_jouees' => count( $parties['historique'] ),
				'nb_scen'   => count( array_filter( $scenarios ) ),
				'mj_ids'    => current_user_can( 'mm_organize' ) ? self::mj_parties( $user_id ) : array(),
			)
		);
	}

	/** @return int[] parties en cours dont l'utilisateur est MJ */
	private static function mj_parties( int $user_id ): array {
		$ids = get_posts(
			array(
				'post_type'      => Partie::TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array(
					array(
						'key'     => 'statut',
						'value'   => array( Partie::STATUT_JOUEE, Partie::STATUT_ANNULEE ),
						'compare' => 'NOT IN',
					),
				),
			)
		);
		return array_values( array_filter( $ids, static fn( $id ) => Roles::is_mj_of( $user_id, $id ) ) );
	}

	private static function detail( int $user_id, int $partie_id ): string {
		$c     = Repository::find( $partie_id, $user_id );
		$is_mj = Roles::can_manage_partie( $user_id, $partie_id );
		if ( Partie::TYPE !== get_post_type( $partie_id ) || ( ! $c && ! $is_mj ) ) {
			return '<div class="mm"><p class="mm-notice mm-notice-error">Cette partie ne fait pas partie de tes parties.</p><p><a href="' . esc_url( Pages::espace_url() ) . '">← Mon espace</a></p></div>';
		}
		$table = array();
		if ( Partie::casting_publie( $partie_id ) && ( $is_mj || ( $c && Repository::STATUT_RETENU === $c->statut ) ) ) {
			foreach ( Repository::for_partie( $partie_id, array( Repository::STATUT_RETENU ) ) as $r ) {
				$table[] = $r;
			}
		}
		return Templates::render(
			'espace-partie',
			array(
				'user_id'     => $user_id,
				'partie_id'   => $partie_id,
				'candidature' => $c,
				'is_mj'       => $is_mj,
				'table'       => $table,
				'documents'   => \MurderManager\Files\Documents::visible_for( $user_id, $partie_id ),
			)
		);
	}

	/** Sur la page publique d'une partie : rappel du personnage pour un joueur retenu. */
	public static function partie_section( int $partie_id, ?object $candidature ): void {
		if ( ! $candidature || Repository::STATUT_RETENU !== $candidature->statut ) {
			return;
		}
		echo '<section class="mm-section mm-mon-role"><h2>Ta place dans cette partie</h2><p>';
		if ( $candidature->personnage_id && Partie::casting_publie( $partie_id ) ) {
			printf( 'Tu joues <strong>%s</strong>. ', esc_html( get_the_title( (int) $candidature->personnage_id ) ) );
		} elseif ( ! \MurderManager\Forms\Questionnaire::is_filled( (int) $candidature->id ) ) {
			echo 'Tu es retenu·e ! Remplis ton questionnaire de casting pour aider les MJ à choisir ton personnage. ';
		} else {
			echo 'Tu es retenu·e ! Le casting arrive bientôt. ';
		}
		printf( '<a class="mm-button" href="%s">Fiches et documents dans mon espace</a></p></section>', esc_url( Pages::espace_url( $partie_id ) ) );
	}
}
