<?php
namespace MurderManager\Admin;

use MurderManager\Discord\Importer;
use MurderManager\HelloAsso\Billetterie;
use MurderManager\HelloAsso\Contributions;
use MurderManager\Organisation\Parties;
use MurderManager\Roles;

defined( 'ABSPATH' ) || exit;

/**
 * Bloc « À traiter » commun au tableau de bord et à la page Billetteries :
 * un résumé en pastilles, puis une section par sujet, toujours présentés de la même façon.
 */
final class ATraiter {

	/**
	 * Tout ce qui attend une action de ce membre dans l'admin.
	 *
	 * @return array<string,array{n:int,titre:string,pastille:string,render:callable}> clé = ancre HTML
	 */
	public static function pour( int $user_id ): array {
		$items = array();
		if ( Roles::is_admin( $user_id ) ) {
			$items['mm-a-valider'] = array(
				'n'        => count( Parties::a_valider() ),
				'titre'    => 'Parties à valider',
				'pastille' => 'partie(s) à valider',
				'render'   => array( Dashboard::class, 'section_validations' ),
			);
		}
		$items['mm-annonces-discord'] = array(
			'n'        => Importer::count_pending_for( $user_id ),
			'titre'    => 'Annonces Discord à relire',
			'pastille' => 'annonce(s) Discord à relire',
			'render'   => array( DiscordImportsPage::class, 'section_a_relire' ),
		);
		if ( Roles::is_admin( $user_id ) ) {
			$items += self::billetteries();
		}
		return $items;
	}

	/** @return array<string,array{n:int,titre:string,pastille:string,render:callable}> */
	public static function billetteries(): array {
		return array(
			'mm-a-lier'            => array(
				'n'        => count( Billetterie::a_preparer() ),
				'titre'    => 'Billetteries à lier',
				'pastille' => 'billetterie(s) à lier',
				'render'   => array( BilletterieAdmin::class, 'section_a_lier' ),
			),
			'mm-a-rembourser'      => array(
				'n'        => count( Contributions::a_rembourser() ),
				'titre'    => 'PAF à rembourser',
				'pastille' => 'PAF à rembourser',
				'render'   => array( HelloAssoAdmin::class, 'section_rembourser' ),
			),
			'mm-tarifs-a-verifier' => array(
				'n'        => count( Billetterie::tarifs_a_verifier() ),
				'titre'    => 'Tarifs à vérifier',
				'pastille' => 'tarif(s) à vérifier',
				'render'   => array( HelloAssoAdmin::class, 'section_verifier' ),
			),
			'mm-paf-orphelins'     => array(
				'n'        => count( Billetterie::orphelins() ),
				'titre'    => 'PAF sans joueureuse',
				'pastille' => 'PAF sans joueureuse',
				'render'   => array( HelloAssoAdmin::class, 'section_orphelins' ),
			),
		);
	}

	public static function total( array $items ): int {
		return (int) array_sum( array_column( $items, 'n' ) );
	}

	public static function render( array $items, string $rien ): void {
		$items = array_filter( $items, static fn( $i ) => $i['n'] > 0 );
		if ( ! $items ) {
			printf( '<div class="notice notice-success inline mm-rien-a-traiter"><p>%s</p></div>', esc_html( $rien ) );
			return;
		}
		echo '<div class="mm-a-traiter">';
		printf( '<h2>À traiter (%d)</h2><ul class="mm-a-traiter-resume">', (int) self::total( $items ) );
		foreach ( $items as $ancre => $i ) {
			printf( '<li><a href="#%s"><strong>%d</strong> %s</a></li>', esc_attr( $ancre ), (int) $i['n'], esc_html( $i['pastille'] ) );
		}
		echo '</ul>';
		foreach ( $items as $ancre => $i ) {
			printf( '<h2 id="%s">%s (%d)</h2>', esc_attr( $ancre ), esc_html( $i['titre'] ), (int) $i['n'] );
			call_user_func( $i['render'] );
		}
		echo '</div>';
	}
}
