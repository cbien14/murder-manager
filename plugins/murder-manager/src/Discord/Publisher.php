<?php
namespace MurderManager\Discord;

use MurderManager\HelloAsso\Billetterie;
use MurderManager\HelloAsso\Contributions;
use MurderManager\PostTypes\Partie;
use MurderManager\PostTypes\Scenario;
use MurderManager\Recruitment\Service;
use MurderManager\Settings;
use MurderManager\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Publie les appels à joueurs dans le salon d'annonces et tient le message à jour.
 * Un fil de discussion est ouvert sous chaque annonce.
 * Les appels à Discord passent par une tâche planifiée pour ne pas ralentir l'admin.
 */
final class Publisher {

	public const HOOK = 'mm_discord_sync_partie';

	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'sync' ) );
		add_action( 'mm_partie_statut_change', array( self::class, 'queue' ) );
		add_action( 'mm_date_fixed', array( self::class, 'queue' ) );
		add_action( 'mm_candidature_status', array( self::class, 'queue_for_candidature' ) );
		// Tout ce qui figure dans l'annonce : places, dates, lieu, texte, MJ, scénario…
		add_action( 'mm_candidature_withdrawn', array( self::class, 'queue_for_candidature' ) );
		add_action( 'mm_partie_modifiee', array( self::class, 'queue' ) );
		add_action( 'save_post_' . Partie::TYPE, array( self::class, 'queue_on_save' ), 20 );
		add_action( 'save_post_' . Scenario::TYPE, array( self::class, 'queue_for_scenario' ), 20 );
	}

	/** Partie enregistrée dans l'admin WordPress. */
	public static function queue_on_save( int $post_id ): void {
		if ( ! wp_is_post_autosave( $post_id ) && ! wp_is_post_revision( $post_id ) ) {
			self::queue( $post_id );
		}
	}

	/** Scénario modifié : durée, nombre de joueur·ses (places par défaut), trigger warnings, image… de ses parties annoncées. */
	public static function queue_for_scenario( int $scenario_id ): void {
		if ( ! self::enabled() || wp_is_post_autosave( $scenario_id ) || wp_is_post_revision( $scenario_id ) ) {
			return;
		}
		$ids = get_posts(
			array(
				'post_type'      => Partie::TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery
					array( 'key' => 'scenario_id', 'value' => $scenario_id ),
					array( 'key' => 'discord_message_id', 'compare' => 'EXISTS' ),
				),
			)
		);
		foreach ( $ids as $pid ) {
			if ( ! in_array( Partie::statut( (int) $pid ), array( Partie::STATUT_JOUEE, Partie::STATUT_ANNULEE ), true ) ) {
				self::queue( (int) $pid );
			}
		}
	}

	public static function enabled(): bool {
		return Client::is_configured() && Settings::get( 'discord_publish_enabled' ) && Settings::get( 'discord_announce_channel' );
	}

	public static function queue( int $partie_id ): void {
		if ( ! self::enabled() || 'publish' !== get_post_status( $partie_id ) ) {
			return;
		}
		// Ne publie que les parties ouvertes, ou met à jour un message déjà publié.
		if ( Partie::STATUT_APPEL !== Partie::statut( $partie_id ) && ! get_post_meta( $partie_id, 'discord_message_id', true ) ) {
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK, array( $partie_id ) ) ) {
			wp_schedule_single_event( time(), self::HOOK, array( $partie_id ) );
		}
	}

	public static function queue_for_candidature( int $candidature_id ): void {
		$c = \MurderManager\Recruitment\Repository::get( $candidature_id );
		if ( $c ) {
			self::queue( (int) $c->partie_id );
		}
	}

	/**
	 * Crée ou met à jour le message Discord de la partie.
	 *
	 * @return true|\WP_Error
	 */
	public static function sync( int $partie_id ) {
		if ( ! self::enabled() ) {
			return new \WP_Error( 'mm_discord', 'Publication Discord désactivée.' );
		}
		$payload    = array(
			'embeds'           => array( self::texte_brut( self::embed( $partie_id ) ) ),
			'allowed_mentions' => array( 'parse' => array() ),
		);
		$message_id = (string) get_post_meta( $partie_id, 'discord_message_id', true );
		$channel_id = (string) get_post_meta( $partie_id, 'discord_channel_id', true ) ?: (string) Settings::get( 'discord_announce_channel' );

		if ( $message_id ) {
			$result = Client::edit_message( $channel_id, $message_id, $payload );
			// Message importé (écrit par un humain) : on ne peut pas l'éditer, ce n'est pas une erreur.
			if ( is_wp_error( $result ) && 403 === ( $result->get_error_data()['status'] ?? 0 ) ) {
				return true;
			}
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			// Annonce publiée avant l'arrivée des fils, ou fil raté : on rattrape tant que la partie n'est pas finie.
			if ( ! in_array( Partie::statut( $partie_id ), array( Partie::STATUT_JOUEE, Partie::STATUT_ANNULEE ), true ) ) {
				self::ouvrir_fil( $partie_id, $channel_id, $message_id );
			}
			return true;
		}

		$payload['content'] = self::texte_brut( self::contenu( $partie_id ) );
		$result             = Client::create_message( $channel_id, $payload );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		update_post_meta( $partie_id, 'discord_message_id', (string) $result['id'] );
		update_post_meta( $partie_id, 'discord_channel_id', $channel_id );
		Client::add_reaction( $channel_id, (string) $result['id'], (string) Settings::get( 'discord_signup_emoji' ) );
		self::ouvrir_fil( $partie_id, $channel_id, (string) $result['id'] );
		return true;
	}

	/**
	 * Ouvre, sous l'annonce, un fil où les joueurs discutent de la partie.
	 * Un échec (permission manquante…) n'empêche pas la publication : on réessaiera à la prochaine mise à jour.
	 */
	public static function ouvrir_fil( int $partie_id, string $channel_id, string $message_id ): void {
		if ( get_post_meta( $partie_id, 'discord_thread_id', true ) ) {
			return;
		}
		$result = Client::start_thread( $channel_id, $message_id, mb_substr( self::texte_brut( get_the_title( $partie_id ) ), 0, 100 ) );
		if ( ! is_wp_error( $result ) ) {
			update_post_meta( $partie_id, 'discord_thread_id', (string) ( $result['id'] ?? $message_id ) );
		} elseif ( 160004 === ( $result->get_error_data()['code'] ?? 0 ) ) {
			// Un fil existe déjà sous ce message (ouvert à la main) : c'est le même ID.
			update_post_meta( $partie_id, 'discord_thread_id', $message_id );
		} else {
			error_log( 'Murder Manager : fil Discord non créé pour la partie ' . $partie_id . ' : ' . $result->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
	}

	/**
	 * Discord affiche le texte tel quel : les entités HTML de WordPress (&rsquo;, &amp;, &#8211;…)
	 * redeviennent les caractères qu'elles représentent.
	 *
	 * @param string|array $valeur
	 * @return string|array
	 */
	public static function texte_brut( $valeur ) {
		if ( is_array( $valeur ) ) {
			return array_map( array( self::class, 'texte_brut' ), $valeur );
		}
		return is_string( $valeur ) ? html_entity_decode( $valeur, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : $valeur;
	}

	/** Texte du nouveau message. Type de jeu toujours précisé : le salon reçoit des murders, des JDR, des GN… */
	public static function contenu( int $partie_id ): string {
		$sid = Partie::scenario_id( $partie_id );
		return '🔍 **Nouvel appel à joueureuses : ' . Scenario::type_label( $sid ) . ( $sid ? ' — ' . get_the_title( $sid ) : '' ) . ' !**';
	}

	public static function embed( int $partie_id ): array {
		$sid     = Partie::scenario_id( $partie_id );
		$retenue = Partie::date_retenue( $partie_id );
		$statut  = Partie::statut( $partie_id );
		$ouverte = in_array( $statut, Service::STATUTS_CANDIDATURE, true );
		$dates   = $retenue ? array( $retenue ) : Partie::dates( $partie_id );

		$fields = array();
		$champ  = static function ( string $name, string $value, bool $inline = false ) use ( &$fields ): void {
			if ( '' !== trim( $value ) ) {
				$fields[] = array( 'name' => $name, 'value' => mb_substr( $value, 0, 1000 ), 'inline' => $inline );
			}
		};

		// Le scénario (son nom est dans le titre) : de quoi parle la partie.
		if ( $sid ) {
			$champ( 'Durée', (string) Scenario::get( $sid, 'duree' ), true );
			$champ( 'Joueur·ses', self::joueurs( $sid ), true );
		}
		$champ( 'MJ', implode( ', ', array_map( array( self::class, 'mention' ), Partie::all_mj_ids( $partie_id ) ) ), true );

		// Quand et où.
		if ( $dates ) {
			$champ(
				$retenue ? 'Date' : 'Dates proposées',
				implode( "\n", array_map( static fn( $d ) => '<t:' . Util::timestamp( $d->debut ) . ':F>', $dates ) )
			);
		}
		if ( $ouverte && Partie::date_limite( $partie_id ) ) {
			$champ( 'Inscriptions jusqu\'au', '<t:' . Util::timestamp( Partie::date_limite( $partie_id ) ) . ':F>' );
		}
		$champ( 'Lieu', Partie::ville( $partie_id ), true );
		$champ( 'PAF', self::paf( $partie_id ), true );
		// Places restantes tant que la partie n'est pas finie : une place peut se libérer après la fin des inscriptions.
		$finie    = in_array( $statut, array( Partie::STATUT_JOUEE, Partie::STATUT_ANNULEE ), true );
		$restantes = Service::places_restantes( $partie_id );
		$champ(
			'Places',
			$finie ? (string) Partie::places_max( $partie_id ) : ( $restantes ? sprintf( '%d / %d disponibles', $restantes, Partie::places_max( $partie_id ) ) : sprintf( 'Complet (%d)', Partie::places_max( $partie_id ) ) ),
			true
		);
		if ( Partie::reservee_adherents( $partie_id ) ) {
			$champ( 'Accès', 'Réservée aux adhérent·es', true );
		}
		$champ( '⚠️ Trigger warnings', implode( ', ', Scenario::trigger_warnings( $sid ) ) );
		if ( $ouverte ) {
			$champ( 'S\'inscrire', (string) get_permalink( $partie_id ) );
		}

		// Description : le pitch du scénario, puis le mot du MJ écrit dans la partie.
		$pitch = $sid ? trim( wp_strip_all_tags( get_the_excerpt( $sid ) ) ) : '';
		$mot   = trim( wp_strip_all_tags( (string) get_post_field( 'post_content', $partie_id ) ) );
		$desc  = $pitch;
		if ( '' !== $mot ) {
			$desc .= ( '' !== $desc ? "\n\n" : '' ) . '**Le mot du MJ** : ' . $mot;
		}

		$titre = get_the_title( $partie_id );
		if ( $sid && get_the_title( $sid ) && false === mb_stripos( $titre, get_the_title( $sid ) ) ) {
			$titre .= ' — ' . get_the_title( $sid );
		}
		$embed = array(
			'title'       => mb_substr( $titre, 0, 250 ),
			'url'         => get_permalink( $partie_id ),
			'description' => mb_substr( $desc, 0, 2000 ),
			'color'       => Partie::STATUT_ANNULEE === $statut ? 0xb3261e : ( $ouverte ? 0x1e7b4f : 0x5b2a86 ),
			'fields'      => $fields,
			'footer'      => array( 'text' => $ouverte ? sprintf( 'Réagis avec %s pour te manifester, puis donne tes dispos sur le site.', Settings::get( 'discord_signup_emoji' ) ) : 'Inscriptions fermées' ),
		);
		if ( $sid && has_post_thumbnail( $sid ) ) {
			$embed['thumbnail'] = array( 'url' => get_the_post_thumbnail_url( $sid, 'medium' ) );
		}
		return $embed;
	}

	/** « 3 à 15 », « 8 », « jusqu'à 10 »… ou '' si rien n'est renseigné. */
	private static function joueurs( int $sid ): string {
		$min = (int) Scenario::get( $sid, 'joueurs_min' );
		$max = (int) Scenario::get( $sid, 'joueurs_max' );
		if ( $min && $max ) {
			return $min === $max ? (string) $min : $min . ' à ' . $max;
		}
		if ( $max ) {
			return 'jusqu\'à ' . $max;
		}
		return $min ? 'à partir de ' . $min : '';
	}

	/** Participation aux frais lue dans la billetterie HelloAsso, « Gratuite », ou '' si inconnue. */
	private static function paf( int $partie_id ): string {
		if ( Billetterie::gratuite( $partie_id ) ) {
			return 'Gratuite';
		}
		$prix = Billetterie::prix( $partie_id );
		if ( null === $prix ) {
			return '';
		}
		if ( 0 === max( $prix ) ) {
			return 'Gratuite';
		}
		$txt = Contributions::euros( $prix['non_adherent'] );
		if ( $prix['adherent'] !== $prix['non_adherent'] ) {
			$txt .= ' · adhérent·e ' . Contributions::euros( $prix['adherent'] );
		}
		return $txt;
	}

	private static function mention( int $user_id ): string {
		$discord = (string) get_user_meta( $user_id, 'mm_discord_id', true );
		return $discord ? '<@' . $discord . '>' : Util::user_name( $user_id );
	}
}
