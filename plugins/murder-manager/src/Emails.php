<?php
namespace MurderManager;

defined( 'ABSPATH' ) || exit;

/**
 * Catalogue des e-mails du site : les admins choisissent lesquels partent et en modifient le texte.
 *
 * Seul ce qui diffère des textes d'origine est enregistré (option mm_emails), si bien que les
 * textes livrés avec le plugin s'appliquent tant qu'un admin n'a rien changé.
 * Les {variables} sont remplacées à l'envoi, valeurs échappées.
 */
final class Emails {

	public const OPTION = 'mm_emails';

	public const GROUPES = array(
		'joueurs' => 'Aux joueureuses',
		'mj'      => 'Aux MJ',
		'admins'  => 'Aux admins',
		'demande' => 'Envoyés quand un·e MJ clique sur un bouton',
	);

	private const ACCUEIL = 'Bonjour {nom},';

	/** Libellés des variables, communs à tous les e-mails. */
	public const VARIABLES = array(
		'nom'        => 'nom de la personne qui reçoit l\'e-mail',
		'partie'     => 'titre de la partie',
		'joueureuse' => 'nom de la joueureuse concerné·e',
		'date'       => 'date de la partie',
		'lieu'       => 'lieu de la partie',
		'personnage' => 'personnage attribué',
		'montant'    => 'montant payé',
		'tarif'      => 'tarif à payer',
		'scenario'   => 'titre du scénario',
		'auteur'     => 'personne à l\'origine de l\'action',
		'precision'  => '« (était retenu·e) » si la personne avait une place, sinon rien',
	);

	/** Valeurs d'exemple pour l'e-mail de test. */
	private const EXEMPLES = array(
		'partie'     => 'Meurtre au manoir — samedi 14 mars',
		'joueureuse' => 'Camille',
		'date'       => 'samedi 14 mars 2026 à 20h00',
		'lieu'       => '12 rue des Lilas, Lyon',
		'personnage' => 'Lady Ashford',
		'montant'    => '10,00 €',
		'tarif'      => 'adhérent·e : 10,00 €',
		'scenario'   => 'Meurtre au manoir',
		'auteur'     => 'Alex',
		'precision'  => ' (était retenu·e)',
	);

	/**
	 * @return array<string,array{groupe:string,titre:string,quand:string,sujet:string,corps:string,vars:string[],force?:bool}>
	 */
	public static function catalogue(): array {
		return array(
			'candidature_joueur'  => array(
				'groupe' => 'joueurs',
				'titre'  => 'Candidature enregistrée',
				'quand'  => 'Quand une personne s\'inscrit à une partie.',
				'sujet'  => 'Candidature enregistrée : {partie}',
				'corps'  => 'Ta candidature pour <em>{partie}</em> est bien enregistrée. Les MJ te tiendront au courant.',
				'vars'   => array( 'partie' ),
			),
			'retenu'              => array(
				'groupe' => 'joueurs',
				'titre'  => 'Retenu·e (questionnaire déjà rempli)',
				'quand'  => 'Quand un·e MJ retient une personne qui a déjà répondu au questionnaire de casting.',
				'sujet'  => 'Tu es retenu·e : {partie}',
				'corps'  => "Bonne nouvelle : tu es retenu·e pour <em>{partie}</em> !\n\nRendez-vous : <strong>{date}</strong>, {lieu}.\n\nLe casting et les fiches arriveront ensuite dans ton espace.",
				'vars'   => array( 'partie', 'date', 'lieu' ),
			),
			'retenu_questionnaire' => array(
				'groupe' => 'joueurs',
				'titre'  => 'Retenu·e (questionnaire à remplir)',
				'quand'  => 'Quand un·e MJ retient une personne qui n\'a pas encore répondu au questionnaire de casting.',
				'sujet'  => 'Tu es retenu·e : {partie}',
				'corps'  => "Bonne nouvelle : tu es retenu·e pour <em>{partie}</em> !\n\nRendez-vous : <strong>{date}</strong>, {lieu}.\n\nProchaine étape : remplis le questionnaire de casting pour aider les MJ à te trouver un rôle. Le casting et les fiches arriveront ensuite dans ton espace.",
				'vars'   => array( 'partie', 'date', 'lieu' ),
			),
			'refuse'              => array(
				'groupe' => 'joueurs',
				'titre'  => 'Non retenu·e',
				'quand'  => 'Quand un·e MJ refuse une candidature.',
				'sujet'  => 'Candidature : {partie}',
				'corps'  => 'Désolé·es, tu n\'as pas été retenu·e pour <em>{partie}</em> cette fois-ci. À bientôt pour une prochaine partie !',
				'vars'   => array( 'partie' ),
			),
			'attente'             => array(
				'groupe' => 'joueurs',
				'titre'  => 'Repassé·e en liste d\'attente',
				'quand'  => 'Quand une personne retenue repasse en liste d\'attente.',
				'sujet'  => 'Liste d\'attente : {partie}',
				'corps'  => 'Tu es repassé·e en liste d\'attente pour <em>{partie}</em>. On te prévient si une place se libère.',
				'vars'   => array( 'partie' ),
			),
			'date_fixee'          => array(
				'groupe' => 'joueurs',
				'titre'  => 'Date fixée',
				'quand'  => 'Quand les MJ fixent la date de la partie, à toutes les candidatures en cours.',
				'sujet'  => 'Date fixée : {partie}',
				'corps'  => "La date de <em>{partie}</em> est fixée au <strong>{date}</strong>.\n\nSi tu n'étais pas disponible ce jour-là, ta candidature passe en liste d'attente.",
				'vars'   => array( 'partie', 'date' ),
			),
			'personnage'          => array(
				'groupe' => 'joueurs',
				'titre'  => 'Personnage attribué',
				'quand'  => 'Quand les MJ publient le casting.',
				'sujet'  => 'Ton personnage pour {partie}',
				'corps'  => "Le casting de <em>{partie}</em> est prêt : tu joueras <strong>{personnage}</strong>.\n\nTa fiche et les documents de jeu seront disponibles dans ton espace dès que les MJ les auront distribués.",
				'vars'   => array( 'partie', 'personnage' ),
			),
			'documents'           => array(
				'groupe' => 'joueurs',
				'titre'  => 'Documents distribués',
				'quand'  => 'Quand les MJ distribuent les fiches et documents de jeu.',
				'sujet'  => 'Tes documents pour {partie}',
				'corps'  => 'Les MJ ont distribué les documents de <em>{partie}</em> : ta fiche et les documents de jeu t\'attendent dans ton espace.',
				'vars'   => array( 'partie' ),
			),
			'paf_recu'            => array(
				'groupe' => 'joueurs',
				'titre'  => 'PAF reçu',
				'quand'  => 'Quand le paiement d\'un PAF est reçu sur HelloAsso.',
				'sujet'  => 'PAF reçu : {partie}',
				'corps'  => 'Nous avons bien reçu ton PAF de {montant} pour <strong>{partie}</strong>. Merci !',
				'vars'   => array( 'partie', 'montant' ),
			),
			'candidature_mj'      => array(
				'groupe' => 'mj',
				'titre'  => 'Nouvelle candidature',
				'quand'  => 'Quand une personne s\'inscrit à une de leurs parties.',
				'sujet'  => 'Nouvelle candidature : {partie}',
				'corps'  => '<strong>{joueureuse}</strong> s\'est inscrit·e à <em>{partie}</em>.',
				'vars'   => array( 'partie', 'joueureuse' ),
			),
			'desistement'         => array(
				'groupe' => 'mj',
				'titre'  => 'Désistement',
				'quand'  => 'Quand une personne retire sa candidature.',
				'sujet'  => 'Désistement : {partie}',
				'corps'  => '<strong>{joueureuse}</strong> s\'est désisté·e de <em>{partie}</em>{precision}.',
				'vars'   => array( 'partie', 'joueureuse', 'precision' ),
			),
			'partie_validee'      => array(
				'groupe' => 'mj',
				'titre'  => 'Partie validée',
				'quand'  => 'Quand un·e admin accepte l\'ouverture de l\'appel à joueureuses.',
				'sujet'  => 'Partie validée : {partie}',
				'corps'  => 'Ta partie <em>{partie}</em> est validée : l\'appel à joueureuses est ouvert.',
				'vars'   => array( 'partie' ),
			),
			'partie_refusee'      => array(
				'groupe' => 'mj',
				'titre'  => 'Partie non validée',
				'quand'  => 'Quand un·e admin refuse l\'ouverture de l\'appel à joueureuses.',
				'sujet'  => 'Partie non validée : {partie}',
				'corps'  => 'L\'ouverture de l\'appel pour <em>{partie}</em> n\'a pas été acceptée en l\'état. Vois avec un·e admin de l\'association, puis refais une demande.',
				'vars'   => array( 'partie' ),
			),
			'co_mj'               => array(
				'groupe' => 'mj',
				'titre'  => 'Ajout comme co-MJ',
				'quand'  => 'Quand un·e MJ ajoute une personne comme co-MJ.',
				'sujet'  => 'Tu es co-MJ : {partie}',
				'corps'  => 'Tu as été ajouté·e comme co-MJ de <em>{partie}</em> : tu peux maintenant gérer cette partie depuis ton espace.',
				'vars'   => array( 'partie' ),
			),
			'scenario_partage'    => array(
				'groupe' => 'mj',
				'titre'  => 'Scénario partagé',
				'quand'  => 'Quand l\'auteur·ice d\'un scénario le partage avec une personne.',
				'sujet'  => 'Scénario partagé : {scenario}',
				'corps'  => '{auteur} partage avec toi le scénario <em>{scenario}</em> : tu peux le modifier et l\'utiliser dans tes parties.',
				'vars'   => array( 'scenario', 'auteur' ),
			),
			'validation_demandee' => array(
				'groupe' => 'admins',
				'titre'  => 'Partie à valider',
				'quand'  => 'Quand un·e MJ demande l\'ouverture de l\'appel d\'une partie qui doit être validée.',
				'sujet'  => 'Partie à valider : {partie}',
				'corps'  => '<strong>{auteur}</strong> propose la partie <em>{partie}</em> et demande l\'ouverture de l\'appel à joueureuses.',
				'vars'   => array( 'partie', 'auteur' ),
			),
			'rappel_questionnaire' => array(
				'groupe' => 'demande',
				'titre'  => 'Rappel du questionnaire',
				'quand'  => 'Quand un·e MJ clique sur « Leur envoyer un rappel » dans l\'onglet Casting.',
				'sujet'  => 'Rappel : ton questionnaire de casting pour {partie}',
				'corps'  => 'Les MJ de <em>{partie}</em> préparent le casting : il leur manque tes réponses au questionnaire.',
				'vars'   => array( 'partie' ),
				'force'  => true,
			),
			'relance_paf'         => array(
				'groupe' => 'demande',
				'titre'  => 'Relance du PAF',
				'quand'  => 'Quand un·e MJ clique sur « Relancer » pour un PAF non payé.',
				'sujet'  => 'Place à régler : {partie}',
				'corps'  => 'Pour confirmer ta place à <strong>{partie}</strong>, il reste ton PAF à payer (tarif {tarif}).',
				'vars'   => array( 'partie', 'tarif' ),
				'force'  => true,
			),
		);
	}

	/* ---- Réglages enregistrés ---- */

	private static function saved(): array {
		$saved = get_option( self::OPTION, array() );
		return is_array( $saved ) ? $saved : array();
	}

	private static function def( string $key ): array {
		$cat = self::catalogue();
		if ( ! isset( $cat[ $key ] ) ) {
			throw new \InvalidArgumentException( "E-mail inconnu : $key" ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		return $cat[ $key ];
	}

	public static function actif( string $key ): bool {
		$def = self::def( $key );
		return ! empty( $def['force'] ) || ! in_array( $key, self::saved()['inactifs'] ?? array(), true );
	}

	public static function sujet( string $key ): string {
		return (string) ( self::saved()['textes'][ $key ]['sujet'] ?? self::def( $key )['sujet'] );
	}

	public static function corps( string $key ): string {
		return (string) ( self::saved()['textes'][ $key ]['corps'] ?? self::def( $key )['corps'] );
	}

	public static function personnalise( string $key ): bool {
		return isset( self::saved()['textes'][ $key ] );
	}

	public static function accueil(): string {
		return (string) ( self::saved()['accueil'] ?? self::ACCUEIL );
	}

	public static function pied(): string {
		return (string) ( self::saved()['pied'] ?? get_bloginfo( 'name' ) );
	}

	private static function store( array $saved ): void {
		update_option( self::OPTION, $saved, false );
	}

	/** @param string[] $actifs clés cochées ; les e-mails obligatoires restent actifs. */
	public static function set_actifs( array $actifs ): void {
		$saved             = self::saved();
		$saved['inactifs'] = array_values( array_diff( array_keys( self::catalogue() ), $actifs ) );
		self::store( $saved );
	}

	public static function set_commun( string $accueil, string $pied ): void {
		$saved = self::saved();
		$accueil = trim( sanitize_text_field( $accueil ) );
		$pied    = trim( sanitize_text_field( $pied ) );
		unset( $saved['accueil'], $saved['pied'] );
		if ( '' !== $accueil && self::ACCUEIL !== $accueil ) {
			$saved['accueil'] = $accueil;
		}
		if ( '' !== $pied && get_bloginfo( 'name' ) !== $pied ) {
			$saved['pied'] = $pied;
		}
		self::store( $saved );
	}

	/** Texte personnalisé ; identique au texte d'origine, il n'est pas gardé. */
	public static function set_texte( string $key, string $sujet, string $corps ): void {
		$def   = self::def( $key );
		$sujet = trim( sanitize_text_field( $sujet ) );
		$corps = trim( str_replace( "\r\n", "\n", wp_kses_post( $corps ) ) );
		$saved = self::saved();
		unset( $saved['textes'][ $key ] );
		if ( '' === $sujet ) {
			$sujet = $def['sujet'];
		}
		if ( '' === $corps ) {
			$corps = $def['corps'];
		}
		if ( $sujet !== $def['sujet'] || $corps !== $def['corps'] ) {
			$saved['textes'][ $key ] = array( 'sujet' => $sujet, 'corps' => $corps );
		}
		self::store( $saved );
	}

	public static function retablir( string $key ): void {
		self::def( $key );
		$saved = self::saved();
		unset( $saved['textes'][ $key ] );
		self::store( $saved );
	}

	/** Le texte s'il annonce un e-mail activé, sinon rien : on n'annonce pas un envoi qui n'a pas lieu. */
	public static function si_actif( string $key, string $texte ): string {
		return self::actif( $key ) ? $texte : '';
	}

	/* ---- Envoi ---- */

	/** Remplace les {variables} ; en HTML, les valeurs sont échappées. Une variable inconnue est laissée telle quelle. */
	public static function remplacer( string $texte, array $vars, bool $html ): string {
		return (string) preg_replace_callback(
			'/\{([a-z_]+)\}/',
			static function ( $m ) use ( $vars, $html ) {
				if ( ! array_key_exists( $m[1], $vars ) ) {
					return $m[0];
				}
				$valeur = html_entity_decode( (string) $vars[ $m[1] ], ENT_QUOTES, 'UTF-8' );
				return $html ? esc_html( $valeur ) : $valeur;
			},
			$texte
		);
	}

	/**
	 * Envoie un e-mail du catalogue, s'il est activé.
	 *
	 * @param int|int[] $user_ids
	 * @param array     $vars variables (valeurs brutes)
	 * @param string    $lien bouton ajouté sous le message (Mail::link)
	 * @return int nombre d'e-mails envoyés
	 */
	public static function envoyer( string $key, $user_ids, array $vars = array(), string $lien = '' ): int {
		if ( ! self::actif( $key ) ) {
			return 0;
		}
		return Mail::to_users(
			$user_ids,
			self::remplacer( self::sujet( $key ), $vars, false ),
			wpautop( self::remplacer( self::corps( $key ), $vars, true ) ) . $lien
		);
	}

	/** E-mail de test avec des valeurs d'exemple. */
	public static function tester( string $key, int $user_id ): int {
		$def = self::def( $key );
		return Mail::to_users(
			$user_id,
			'[Test] ' . self::remplacer( self::sujet( $key ), self::EXEMPLES, false ),
			wpautop( self::remplacer( self::corps( $key ), self::EXEMPLES, true ) )
				. Mail::link( home_url( '/' ), 'Bouton de l\'e-mail' )
				. '<p style="color:#777;font-size:12px">E-mail de test : « ' . esc_html( $def['titre'] ) . ' », avec des valeurs d\'exemple.</p>'
		);
	}
}
