<?php
namespace MurderManager\Admin;

use MurderManager\Recruitment\Repository;
use MurderManager\Stats;

defined( 'ABSPATH' ) || exit;

/**
 * Écran « Statistiques » : parties, joueur·ses, scénarios et MJ, par saison. Réservé aux admins.
 */
final class StatsPage {

	public const SLUG = 'mm-statistiques';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 19 );
	}

	public static function menu(): void {
		add_submenu_page( Menu::SLUG, 'Statistiques', 'Statistiques', 'mm_manage_all', self::SLUG, array( self::class, 'render' ) );
	}

	public static function render(): void {
		if ( ! current_user_can( 'mm_manage_all' ) ) {
			wp_die( 'Accès refusé.', 'Accès refusé', array( 'response' => 403 ) );
		}
		$saisons = Stats::saisons();
		$cle     = sanitize_key( $_GET['saison'] ?? Stats::saison_courante() ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! isset( $saisons[ $cle ] ) ) {
			$cle = Stats::saison_courante();
		}
		$periode = Stats::periode( $cle );
		$s       = Stats::calculer( $periode );

		echo '<div class="wrap mm-stats"><h1>Statistiques</h1>';
		printf( '<form method="get" class="mm-stats-periode"><input type="hidden" name="page" value="%s"><label for="mm-saison">Période </label><select id="mm-saison" name="saison">', esc_attr( self::SLUG ) );
		foreach ( $saisons as $valeur => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $valeur ), selected( $valeur, $cle, false ), esc_html( $label ) );
		}
		echo '</select> <button class="button">Afficher</button></form>';
		echo '<p class="description">Une partie compte dans la saison de sa date retenue, à défaut de sa première date proposée. Les parties en préparation ne sont pas comptées.</p>';

		self::parties( $s );
		self::joueurs( $s, null === $periode['debut'] );
		self::scenarios_mj( $s );
		echo '</div>';
	}

	/** @param array<string,int|string> $chiffres libellé => valeur */
	private static function chiffres( array $chiffres ): void {
		echo '<ul class="mm-stats-chiffres">';
		foreach ( $chiffres as $label => $valeur ) {
			printf( '<li><strong>%s</strong> <span>%s</span></li>', esc_html( (string) $valeur ), esc_html( $label ) );
		}
		echo '</ul>';
	}

	/** @param array<int,array<int,string|int>> $lignes */
	private static function tableau( array $entetes, array $lignes, string $vide ): void {
		if ( ! $lignes ) {
			printf( '<p><em>%s</em></p>', esc_html( $vide ) );
			return;
		}
		echo '<table class="widefat striped mm-stats-table"><thead><tr>';
		foreach ( $entetes as $entete ) {
			printf( '<th>%s</th>', esc_html( $entete ) );
		}
		echo '</tr></thead><tbody>';
		foreach ( $lignes as $ligne ) {
			echo '<tr>';
			foreach ( $ligne as $cellule ) {
				printf( '<td>%s</td>', esc_html( (string) $cellule ) );
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	private static function pourcent( float $part ): string {
		return number_format_i18n( $part * 100 ) . ' %';
	}

	private static function parties( array $s ): void {
		$p = $s['parties'];
		echo '<h2>Parties</h2>';
		self::chiffres(
			array(
				'jouées'               => $p['jouees'],
				'en cours ou à venir'  => $p['a_venir'],
				'annulées'             => $p['annulees'],
				'de remplissage moyen' => null === $s['remplissage'] ? '–' : self::pourcent( $s['remplissage'] ),
			)
		);
		printf(
			'<p>Origine : %d créée(s) sur le site, %d importée(s) de Discord. Le remplissage compare les joueureuses retenu·es aux places, sur les parties jouées.</p>',
			(int) $p['origine']['site'],
			(int) $p['origine']['discord']
		);
		echo '<h3>Parties jouées par type de jeu</h3>';
		$types  = \MurderManager\PostTypes\Scenario::types();
		$lignes = array();
		foreach ( $p['types'] as $slug => $n ) {
			$lignes[] = array( $types[ $slug ] ?? $slug, $n );
		}
		self::tableau( array( 'Type de jeu', 'Parties jouées' ), $lignes, 'Aucune partie jouée sur la période.' );

		echo '<h3>Parties jouées par mois</h3>';
		$lignes = array();
		foreach ( $p['par_mois'] as $mois => $n ) {
			$lignes[] = array( ucfirst( wp_date( 'F Y', strtotime( $mois . '-15 12:00:00' ) ) ), $n );
		}
		self::tableau( array( 'Mois', 'Parties jouées' ), $lignes, 'Aucune partie jouée sur la période.' );
	}

	private static function joueurs( array $s, bool $depuis_toujours ): void {
		$j = $s['joueurs'];
		echo '<h2>Joueur·ses</h2>';
		$chiffres = array( 'joueur·ses distinct·es' => $j['total'] );
		if ( ! $depuis_toujours ) {
			$chiffres['nouveaux·elles'] = $j['nouveaux'];
		}
		$chiffres['adhérent·es'] = $j['total'] ? self::pourcent( $j['adherents'] / $j['total'] ) : '–';
		self::chiffres( $chiffres );
		echo '<p class="description">Personnes retenues sur une partie jouée. « Nouveaux·elles » : première partie jouée sur la période. La part d\'adhérent·es reflète le statut actuel des comptes.</p>';

		echo '<h3>Les plus actif·ves</h3>';
		self::tableau(
			array( 'Joueur·se', 'Parties jouées' ),
			array_map( static fn( $p ) => array( $p['nom'], $p['parties'] ), $j['top'] ),
			'Personne n\'a encore joué sur la période.'
		);

		echo '<h3>Candidatures</h3>';
		$lignes = array();
		foreach ( Repository::STATUTS as $statut => $label ) {
			$lignes[] = array( $label, $s['candidatures'][ $statut ] ?? 0 );
		}
		self::tableau( array( 'Issue', 'Candidatures' ), array_sum( array_column( $lignes, 1 ) ) ? $lignes : array(), 'Aucune candidature sur la période.' );
	}

	private static function scenarios_mj( array $s ): void {
		echo '<h2>Scénarios et MJ</h2>';
		echo '<h3>Scénarios les plus joués</h3>';
		$lignes = array();
		foreach ( $s['scenarios'] as $sid => $n ) {
			$lignes[] = array( $sid ? get_the_title( $sid ) : 'Sans scénario', $n );
		}
		self::tableau( array( 'Scénario', 'Parties jouées' ), $lignes, 'Aucune partie jouée sur la période.' );

		echo '<h3>Scénarios jamais joués</h3>';
		echo '<p class="description">Toutes périodes confondues.</p>';
		if ( $s['jamais_joues'] ) {
			echo '<ul class="ul-disc">';
			foreach ( $s['jamais_joues'] as $sid ) {
				printf( '<li><a href="%s">%s</a></li>', esc_url( (string) get_edit_post_link( $sid ) ), esc_html( get_the_title( $sid ) ) );
			}
			echo '</ul>';
		} else {
			echo '<p><em>Tous les scénarios ont été joués au moins une fois.</em></p>';
		}

		echo '<h3>Parties par MJ</h3>';
		$lignes = array();
		foreach ( $s['mjs'] as $uid => $n ) {
			$user     = get_userdata( (int) $uid );
			$lignes[] = array( $user ? $user->display_name : 'Compte supprimé', $n['jouees'], $n['a_venir'] );
		}
		self::tableau( array( 'MJ', 'Jouées', 'En cours ou à venir' ), $lignes, 'Aucune partie sur la période.' );
	}
}
