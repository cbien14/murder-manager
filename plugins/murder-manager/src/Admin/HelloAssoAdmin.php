<?php
namespace MurderManager\Admin;

use MurderManager\HelloAsso\Adhesions;
use MurderManager\HelloAsso\Billetterie;
use MurderManager\HelloAsso\Client;
use MurderManager\HelloAsso\Contributions;
use MurderManager\Recruitment\Repository;
use MurderManager\Roles;
use MurderManager\Util;

defined( 'ABSPATH' ) || exit;

/**
 * HelloAsso dans l'admin : outils des réglages et suivi au tableau de bord.
 */
final class HelloAssoAdmin {

	public static function register(): void {
		add_action( 'admin_post_mm_helloasso', array( self::class, 'outil' ) );
		add_action( 'admin_post_mm_helloasso_rembourse', array( self::class, 'rembourse' ) );
		add_action( 'mm_dashboard_top', array( self::class, 'dashboard' ), 20 );
	}

	private static function garde(): void {
		if ( ! Roles::is_admin( get_current_user_id() ) ) {
			wp_die( 'Accès refusé.', 'Accès refusé', array( 'response' => 403 ) );
		}
	}

	public static function outil(): void {
		$outil = sanitize_key( $_GET['outil'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
		check_admin_referer( 'mm_helloasso_' . $outil );
		self::garde();
		if ( 'test' === $outil ) {
			$r   = Client::is_configured() ? Client::test() : new \WP_Error( 'mm', 'Renseigne l\'identifiant, le secret et l\'organisation.' );
			$arg = is_wp_error( $r ) ? array( 'mm_err' => $r->get_error_message() ) : array( 'mm_ok' => 'Connecté à HelloAsso : ' . $r . ( Client::sandbox() ? ' (mode test).' : ' (mode réel).' ) );
		} elseif ( 'adhesions' === $outil ) {
			$r   = Adhesions::sync();
			$msg = sprintf( '%d adhésion(s) lue(s), %d compte(s) adhérent·e(s) grâce à HelloAsso.', $r['lues'], $r['reliees'] );
			$arg = $r['erreurs'] ? array( 'mm_err' => $msg . ' Erreurs : ' . implode( ' | ', $r['erreurs'] ) ) : array( 'mm_ok' => $msg );
		} else {
			$arg = array( 'mm_ok' => sprintf( '%d billetterie(s) relue(s).', Billetterie::relire_toutes() ) );
		}
		wp_safe_redirect( SettingsPage::url( $arg ) );
		exit;
	}

	public static function rembourse(): void {
		$id = absint( $_GET['paiement'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		check_admin_referer( 'mm_helloasso_rembourse_' . $id );
		self::garde();
		Contributions::marquer_rembourse( $id, get_current_user_id() );
		wp_safe_redirect( wp_get_referer() ?: admin_url( 'admin.php?page=' . Menu::SLUG ) );
		exit;
	}

	/** Sous le bloc « À traiter » : informations HelloAsso qui ne demandent pas d'action immédiate. */
	public static function dashboard(): void {
		if ( Roles::is_admin( get_current_user_id() ) ) {
			self::section_adhesions();
		}
	}

	/** Nombre de choses qui attendent un·e admin côté billetteries (compteur du menu). */
	public static function nb_a_traiter(): int {
		return ATraiter::total( ATraiter::billetteries() );
	}

	public static function section_rembourser(): void {
		$rembourser = Contributions::a_rembourser();
		if ( $rembourser ) {
			echo '<p>Remboursez dans HelloAsso (Paiements › la commande › Rembourser), puis notez-le ici. Un PAF remboursé dans HelloAsso est aussi noté tout seul à la relecture de la billetterie.</p>';
			echo '<table class="widefat striped"><thead><tr><th>Joueureuse</th><th>Partie</th><th>Montant</th><th>Raison</th><th></th></tr></thead><tbody>';
			foreach ( $rembourser as $p ) {
				$c = Repository::get( (int) $p->candidature_id );
				printf(
					'<tr><td>%s</td><td><a href="%s">%s</a></td><td>%s</td><td>%s</td><td><a class="button" href="%s">Remboursé</a></td></tr>',
					esc_html( $c ? Repository::display_name( $c ) : Util::user_name( (int) $p->user_id ) ),
					esc_url( Contributions::url_partie( (int) $p->partie_id ) ),
					esc_html( get_the_title( (int) $p->partie_id ) ?: 'Partie supprimée' ),
					esc_html( Contributions::euros( (int) $p->montant ) . ( Contributions::MOYEN_LIQUIDE === $p->moyen ? ' (hors HelloAsso)' : ' — commande ' . $p->order_id ) ),
					esc_html( (string) $p->note ),
					esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=mm_helloasso_rembourse&paiement=' . (int) $p->id ), 'mm_helloasso_rembourse_' . (int) $p->id ) )
				);
			}
			echo '</tbody></table>';
		}
	}

	public static function section_verifier(): void {
		$verifier = Billetterie::tarifs_a_verifier();
		if ( $verifier ) {
			echo '<p>Ces joueureuses ont payé un PAF moins cher que leur tarif. Demandez-leur le complément, ou acceptez le tarif.</p>';
			echo '<table class="widefat striped"><thead><tr><th>Joueureuse</th><th>Partie</th><th>PAF payé</th><th>Tarif attendu</th><th></th></tr></thead><tbody>';
			foreach ( $verifier as $p ) {
				$prix = Billetterie::prix( (int) $p->partie_id );
				printf(
					'<tr><td>%s</td><td><a href="%s">%s</a></td><td>%s</td><td>%s</td><td><a class="button" href="%s">Accepter ce tarif</a></td></tr>',
					esc_html( Util::user_name( (int) $p->user_id ) ),
					esc_url( BilletterieAdmin::url( (int) $p->partie_id ) ),
					esc_html( get_the_title( (int) $p->partie_id ) ),
					esc_html( trim( $p->tarif . ' — ' . Contributions::euros( (int) $p->montant ), ' —' ) ),
					esc_html( Billetterie::TARIFS[ $p->tarif_attendu ] . ' — ' . Contributions::euros( (int) $prix[ $p->tarif_attendu ] ) ),
					esc_url( Billetterie::lien( 'accepter', (int) $p->id ) )
				);
			}
			echo '</tbody></table>';
		}
	}

	public static function section_orphelins(): void {
		$orphelins = Billetterie::orphelins();
		if ( $orphelins ) {
			echo '<p>Paiements que le site n\'a pas pu relier à un·e joueureuse de la partie (adresse e-mail différente de celle du compte, ou personne sans candidature). Corrigez l\'e-mail du compte ou la candidature puis relisez la billetterie, ou retirez le paiement de la liste.</p><ul>';
			foreach ( $orphelins as $p ) {
				printf(
					'<li><a href="%s">%s</a> : %s, %s <a href="%s">Retirer de la liste</a></li>',
					esc_url( BilletterieAdmin::url( (int) $p->partie_id ) ),
					esc_html( get_the_title( (int) $p->partie_id ) ?: 'Partie supprimée' ),
					esc_html( (string) $p->note ),
					esc_html( trim( $p->tarif . ' ' . Contributions::euros( (int) $p->montant ) ) ),
					esc_url( Billetterie::lien( 'ignorer', (int) $p->id ) )
				);
			}
			echo '</ul>';
		}
	}

	private static function section_adhesions(): void {
		$seuls = Adhesions::non_reliees();
		if ( $seuls ) {
			printf( '<h2>À savoir : adhésions sans compte sur le site (%d)</h2><p>Ces adhérent·es deviendront adhérent·es sur le site dès qu\'iels créeront un compte avec la même adresse e-mail (ou si vous corrigez l\'e-mail de leur compte).</p><details><summary>Voir la liste</summary><ul>', count( $seuls ) );
			foreach ( $seuls as $a ) {
				printf( '<li>%s — %s (adhésion du %s)</li>', esc_html( $a->nom ?: '?' ), esc_html( $a->email ), esc_html( Util::format_datetime( $a->date_adhesion, 'j M Y' ) ) );
			}
			echo '</ul></details>';
		}
	}
}
