<?php
namespace MurderManager\Discord;

use MurderManager\PostTypes\Scenario;

defined( 'ABSPATH' ) || exit;

/**
 * Extrait au mieux les infos d'une annonce de partie rédigée librement sur Discord.
 * Le résultat est toujours relu par un MJ avant de créer la partie.
 */
final class MessageParser {

	private const MOIS = array(
		'janvier' => 1, 'janv' => 1, 'fevrier' => 2, 'fev' => 2, 'mars' => 3, 'avril' => 4, 'avr' => 4,
		'mai' => 5, 'juin' => 6, 'juillet' => 7, 'juil' => 7, 'aout' => 8, 'septembre' => 9, 'sept' => 9,
		'octobre' => 10, 'oct' => 10, 'novembre' => 11, 'nov' => 11, 'decembre' => 12, 'dec' => 12,
	);

	private const MOTS_CLES = '/\b(murder|partie|session|sc[ée]nario|places?|joueur|joueuse|joueureuses?|inscri|gn|jdr|enqu[êe]te|mj)\b/iu';

	/** Mots qui trahissent le type de jeu, dans l'ordre de priorité. */
	private const TYPES = array(
		'jdr'    => '/\b(jdr|jeux? de r[ôo]les?)\b/iu',
		'gn'     => '/\b(gn|grandeur nature)\b/iu',
		'murder' => '/\bmurders?\b/iu',
	);

	/**
	 * @param string $content  texte du message
	 * @param int    $posted   timestamp de publication (pour deviner l'année)
	 * @return array{titre:string,scenario_id:int,type_jeu:string,dates:string[],lieu:string,places:int,est_annonce:bool}
	 */
	public static function parse( string $content, int $posted ): array {
		$dates = array_values( array_unique( array_merge( self::discord_timestamps( $content ), self::french_dates( $content, $posted ) ) ) );
		sort( $dates );
		$scenario = self::match_scenario( $content );

		return array(
			'titre'       => self::title( $content ),
			'scenario_id' => $scenario,
			'type_jeu'    => $scenario ? \MurderManager\PostTypes\Scenario::type_jeu( $scenario ) : self::type_jeu( $content ),
			'dates'       => $dates,
			'lieu'        => self::lieu( $content ),
			'places'      => self::places( $content ),
			'est_annonce' => (bool) ( $dates || $scenario ) && ( $scenario || preg_match( self::MOTS_CLES, $content ) ),
		);
	}

	/** Type de jeu deviné d'après les mots du message ('' si rien ne le dit). */
	public static function type_jeu( string $content ): string {
		foreach ( self::TYPES as $type => $regex ) {
			if ( preg_match( $regex, $content ) ) {
				return $type;
			}
		}
		return '';
	}

	private static function norm( string $s ): string {
		return strtolower( remove_accents( $s ) );
	}

	/** Première ligne non vide, débarrassée du markdown et des emojis. */
	public static function title( string $content ): string {
		foreach ( preg_split( '/\R/u', $content ) as $line ) {
			$line = preg_replace( '/<[@#:a-z]*\d+>|[*_`~#>|]+/u', '', $line );
			$line = trim( preg_replace( '/[^\p{L}\p{N}\p{P}\p{Zs}]/u', '', $line ) );
			if ( mb_strlen( $line ) >= 3 ) {
				return mb_substr( $line, 0, 120 );
			}
		}
		return '';
	}

	/** <t:1735000000> ou <t:1735000000:F> */
	private static function discord_timestamps( string $content ): array {
		preg_match_all( '/<t:(\d{9,11})(?::[tTdDfFR])?>/', $content, $m );
		return array_map( static fn( $ts ) => wp_date( 'Y-m-d H:i:00', (int) $ts ), $m[1] );
	}

	private static function french_dates( string $content, int $posted ): array {
		$text  = self::norm( preg_replace( '/<t:\d+(?::\w)?>/', ' ', $content ) );
		$found = array();
		$tz    = wp_timezone();
		$time  = '(?:\s*(?:a|des|vers|,)?\s*(\d{1,2})\s*(?:h|:)\s*(\d{2})?)?';

		// « samedi 12 avril 2025 à 20h30 », « le 3 mai », « 1er juin »
		$mois = implode( '|', array_keys( self::MOIS ) );
		if ( preg_match_all( '/\b(\d{1,2})(?:er)?\s+(' . $mois . ')\.?(?:\s+(\d{4}))?' . $time . '/u', $text, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $x ) {
				$found[] = self::build( (int) $x[1], self::MOIS[ $x[2] ], isset( $x[3] ) && '' !== $x[3] ? (int) $x[3] : null, $x[4] ?? '', $x[5] ?? '', $posted, $tz );
			}
		}
		// « 12/04 », « 12/04/2025 », « 12.04 à 20h »
		if ( preg_match_all( '/\b(\d{1,2})[\/.](\d{1,2})(?:[\/.](\d{2,4}))?\b' . $time . '/u', $text, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $x ) {
				$year = isset( $x[3] ) && '' !== $x[3] ? (int) $x[3] : null;
				if ( $year && $year < 100 ) {
					$year += 2000;
				}
				if ( (int) $x[2] >= 1 && (int) $x[2] <= 12 ) {
					$found[] = self::build( (int) $x[1], (int) $x[2], $year, $x[4] ?? '', $x[5] ?? '', $posted, $tz );
				}
			}
		}
		return array_values( array_filter( $found ) );
	}

	/** Construit une date ; sans année, prend la prochaine occurrence après la publication du message. */
	private static function build( int $day, int $month, ?int $year, string $hour, string $minute, int $posted, \DateTimeZone $tz ): ?string {
		$h = '' !== $hour ? (int) $hour : 20;
		$i = '' !== $minute ? (int) $minute : 0;
		if ( $h > 23 || $i > 59 ) {
			return null;
		}
		$ref = ( new \DateTimeImmutable( '@' . $posted ) )->setTimezone( $tz );
		$y   = $year ?? (int) $ref->format( 'Y' );
		if ( ! checkdate( $month, $day, $y ) ) {
			return null;
		}
		$date = $ref->setDate( $y, $month, $day )->setTime( $h, $i );
		if ( null === $year && $date < $ref->modify( '-1 day' ) ) {
			$date = $date->modify( '+1 year' );
		}
		return $date->format( 'Y-m-d H:i:00' );
	}

	private static function lieu( string $content ): string {
		if ( preg_match( '/(?:📍|🏠|lieu\s*:|où\s*:|ou\s*:|adresse\s*:|chez\s)\s*(.+)/iu', $content, $m ) ) {
			$lieu = preg_replace( '/^\s*(?:lieu|où|ou|adresse)\s*:\s*/iu', '', $m[1] );
			return trim( preg_replace( '/[*_`]+/', '', $lieu ) );
		}
		return '';
	}

	private static function places( string $content ): int {
		if ( preg_match( '/(\d{1,2})\s*(?:places?|joueureuses?|joueur(?:[·.]?euse)?s?|joueur·?se?s?|joueuses|participant(?:[·.]?e)?s?|pj)\b/iu', $content, $m ) ) {
			return (int) $m[1];
		}
		return 0;
	}

	private static function match_scenario( string $content ): int {
		$text = self::norm( $content );
		$best = 0;
		$len  = 0;
		foreach ( get_posts( array( 'post_type' => Scenario::TYPE, 'posts_per_page' => -1, 'post_status' => array( 'publish', 'private', 'draft' ) ) ) as $s ) {
			$title = self::norm( $s->post_title );
			if ( mb_strlen( $title ) > $len && false !== strpos( $text, $title ) ) {
				$best = (int) $s->ID;
				$len  = mb_strlen( $title );
			}
		}
		return $best;
	}
}
