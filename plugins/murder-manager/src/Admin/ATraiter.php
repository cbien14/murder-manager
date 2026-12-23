<?php
namespace MurderManager\Admin;

use MurderManager\Discord\Importer;
use MurderManager\HelloAsso\Billetterie;
use MurderManager\HelloAsso\Contributions;
use MurderManager\Organisation\Parties;
use MurderManager\Roles;

defined( 'ABSPATH' ) || exit;

/**
 * Ce qui attend une action dans l'admin, présenté de la même façon au tableau de bord et sur la page Billetteries :
 * une section par sujet, avec son nombre.
 */
final class ATraiter {

	/**
	 * Tout ce qui attend une action de ce membre dans l'admin.
	 *
	 * @return array<string,array{n:int,titre:string,render:callable}> clé = ancre HTML
	 */
	public static function pour( int $user_id ): array {
		$items = array();
		if ( Roles::is_admin( $user_id ) ) {
			$items['mm-a-valider'] = array(
				'n'        => count( Parties::a_valider() ),
				'titre'    => 'Parties à valider',
				'render'   => array( Dashboard::class, 'section_validations' ),
			);
		}
		$items['mm-annonces-discord'] = array(
			'n'        => Importer::count_pending_for( $user_id ),
			'titre'    => 'Annonces Discord à relire',
			'render'   => array( DiscordImportsPage::class, 'section_a_relire' ),
		);
		if ( Roles::is_admin( $user_id ) ) {
			$items += self::billetteries();
		}
		return $items;
	}

	/** @return array<string,array{n:int,titre:string,render:callable}> */
	public static function billetteries(): array {
		return array(
			'mm-a-lier'            => array(
				'n'        => count( Billetterie::a_preparer() ),
				'titre'    => 'Billetteries à lier',
				'render'   => array( BilletterieAdmin::class, 'section_a_lier' ),
			),
			'mm-a-rembourser'      => array(
				'n'        => count( Contributions::a_rembourser() ),
				'titre'    => 'PAF à rembourser',
				'render'   => array( HelloAssoAdmin::class, 'section_rembourser' ),
			),
			'mm-tarifs-a-verifier' => array(
				'n'        => count( Billetterie::tarifs_a_verifier() ),
				'titre'    => 'Tarifs à vérifier',
				'render'   => array( HelloAssoAdmin::class, 'section_verifier' ),
			),
			'mm-paf-orphelins'     => array(
				'n'        => count( Billetterie::orphelins() ),
				'titre'    => 'PAF sans joueureuse',
				'render'   => array( HelloAssoAdmin::class, 'section_orphelins' ),
			),
		);
	}

	public static function total( array $items ): int {
		return (int) array_sum( array_column( $items, 'n' ) );
	}

	/** Une section par sujet qui attend quelque chose (titre avec le nombre, puis son contenu), ou un message si tout est à jour. */
	public static function render( array $items, string $rien ): void {
		$items = array_filter( $items, static fn( $i ) => $i['n'] > 0 );
		if ( ! $items ) {
			printf( '<div class="notice notice-success inline mm-rien-a-traiter"><p>%s</p></div>', esc_html( $rien ) );
			return;
		}
		foreach ( $items as $ancre => $i ) {
			printf( '<h2 id="%s">%s (%d)</h2>', esc_attr( $ancre ), esc_html( $i['titre'] ), (int) $i['n'] );
			call_user_func( $i['render'] );
		}
	}
}
