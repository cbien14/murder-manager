<?php
/**
 * Liste de parties (cartes).
 * Surchargeable : {theme}/murder-manager/appels.php
 *
 * @var int[]                $parties
 * @var string               $titre
 * @var array<string,string> $types type de jeu => nom, pour le filtre (vide : pas de filtre)
 * @var string               $type  type filtré ('' : tous)
 */

use MurderManager\PostTypes\Partie;
use MurderManager\PostTypes\Scenario;
use MurderManager\Recruitment\Service;
use MurderManager\Util;

defined( 'ABSPATH' ) || exit;
?>
<div class="mm mm-appels">
	<?php if ( $titre ) : ?><h2><?php echo esc_html( $titre ); ?></h2><?php endif; ?>
	<?php if ( ! empty( $types ) ) : ?>
		<nav class="mm-filtre-types" aria-label="Type de jeu">
			<a href="<?php echo esc_url( remove_query_arg( 'type' ) ); ?>"<?php echo '' === $type ? ' aria-current="true"' : ''; ?>>Tous</a>
			<?php foreach ( $types as $slug => $nom ) : ?>
				<a href="<?php echo esc_url( add_query_arg( 'type', $slug ) ); ?>"<?php echo $slug === $type ? ' aria-current="true"' : ''; ?>><?php echo esc_html( $nom ); ?></a>
			<?php endforeach; ?>
		</nav>
	<?php endif; ?>
	<?php if ( ! $parties ) : ?>
		<p class="mm-muted">Aucune partie pour le moment. Reviens bientôt !</p>
	<?php else : ?>
		<div class="mm-grid">
			<?php foreach ( $parties as $pid ) : ?>
				<?php
				$sid     = Partie::scenario_id( $pid );
				$retenue = Partie::date_retenue( $pid );
				$dates   = Partie::dates( $pid );
				$genres  = $sid ? wp_get_post_terms( $sid, Scenario::TAXONOMY, array( 'fields' => 'names' ) ) : array();
				$ouverte = in_array( Partie::statut( $pid ), Service::STATUTS_CANDIDATURE, true );
				?>
				<article class="mm-card mm-appel">
					<a class="mm-card-link" href="<?php echo esc_url( get_permalink( $pid ) ); ?>">
						<?php if ( $sid && has_post_thumbnail( $sid ) ) : ?>
							<?php echo get_the_post_thumbnail( $sid, 'medium_large', array( 'class' => 'mm-card-img' ) ); ?>
						<?php else : ?>
							<div class="mm-card-img mm-card-img-placeholder" aria-hidden="true">🔍</div>
						<?php endif; ?>
						<div class="mm-card-body">
							<div class="mm-badges">
								<?php echo Scenario::type_badge_html( $sid ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
								<span class="mm-badge mm-statut-<?php echo esc_attr( Partie::statut( $pid ) ); ?>"><?php echo esc_html( Partie::statut_label( $pid ) ); ?></span>
								<?php if ( Partie::reservee_adherents( $pid ) ) : ?><span class="mm-badge mm-badge-adherents">Adhérent·es</span><?php endif; ?>
								<?php foreach ( $genres as $g ) : ?><span class="mm-badge mm-badge-genre"><?php echo esc_html( $g ); ?></span><?php endforeach; ?>
							</div>
							<h3><?php echo esc_html( get_the_title( $pid ) ); ?></h3>
							<?php echo Scenario::trigger_warnings_html( $sid ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
							<p class="mm-muted">
								<?php
								if ( $retenue ) {
									echo esc_html( Util::format_datetime( $retenue->debut ) );
								} elseif ( $dates ) {
									echo esc_html( count( $dates ) . ' date(s) proposée(s) — à partir du ' . Util::format_datetime( $dates[0]->debut, 'j F' ) );
								}
								?>
								<?php if ( Partie::ville( $pid ) ) : ?><br><?php echo esc_html( Partie::ville( $pid ) ); ?><?php endif; ?>
							</p>
							<?php if ( $ouverte ) : ?>
								<p class="mm-places"><strong><?php echo (int) Service::places_restantes( $pid ); ?></strong> / <?php echo (int) Partie::places_max( $pid ); ?> places disponibles</p>
							<?php endif; ?>
						</div>
					</a>
				</article>
			<?php endforeach; ?>
		</div>
	<?php endif; ?>
</div>
