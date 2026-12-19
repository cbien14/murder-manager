<?php
/**
 * Espace joueur : onglets À venir / Candidatures / Historique.
 * Surchargeable : {theme}/murder-manager/espace.php
 *
 * @var int    $user_id
 * @var array  $parties   ['a_venir' => object[], 'recrutement' => object[], 'historique' => object[]]
 * @var string $tab
 * @var int    $nb_jouees
 * @var int    $nb_scen
 * @var int[]  $mj_ids
 */

use MurderManager\Front\Pages;
use MurderManager\Front\Templates;
use MurderManager\PostTypes\Partie;
use MurderManager\Recruitment\Repository;
use MurderManager\Util;

defined( 'ABSPATH' ) || exit;

$onglets = array(
	'a_venir'     => 'À venir',
	'recrutement' => 'Candidatures en cours',
	'historique'  => 'Historique',
);
?>
<div class="mm mm-espace">
	<?php echo Templates::flash_html(); // phpcs:ignore WordPress.Security.EscapeOutput ?>
	<?php do_action( 'mm_espace_top', $user_id ); ?>

	<div class="mm-stats">
		<div class="mm-stat"><strong><?php echo count( $parties['a_venir'] ); ?></strong> à venir</div>
		<div class="mm-stat"><strong><?php echo (int) $nb_jouees; ?></strong> partie(s) jouée(s)</div>
		<div class="mm-stat"><strong><?php echo (int) $nb_scen; ?></strong> scénario(s) découvert(s)</div>
	</div>

	<?php if ( $mj_ids ) : ?>
		<section class="mm-section">
			<h2>Mes parties en tant que MJ</h2>
			<ul class="mm-list">
				<?php foreach ( $mj_ids as $pid ) : ?>
					<li class="mm-list-item">
						<div>
							<h3><?php echo esc_html( get_the_title( $pid ) ); ?></h3>
							<span class="mm-badge mm-statut-<?php echo esc_attr( Partie::statut( $pid ) ); ?>"><?php echo esc_html( Partie::statut_label( $pid ) ); ?></span>
						</div>
						<a class="mm-button" href="<?php echo esc_url( admin_url( 'admin.php?page=mm-candidatures&partie=' . $pid ) ); ?>">Gérer</a>
					</li>
				<?php endforeach; ?>
			</ul>
		</section>
	<?php endif; ?>

	<nav class="mm-tabs" aria-label="Mes parties">
		<?php foreach ( $onglets as $key => $label ) : ?>
			<a href="<?php echo esc_url( add_query_arg( 'onglet', $key, Pages::espace_url() ) ); ?>" class="<?php echo $tab === $key ? 'is-active' : ''; ?>" <?php echo $tab === $key ? 'aria-current="page"' : ''; ?>>
				<?php echo esc_html( $label ); ?> (<?php echo count( $parties[ $key ] ); ?>)
			</a>
		<?php endforeach; ?>
	</nav>

	<?php if ( ! $parties[ $tab ] ) : ?>
		<p class="mm-muted">
			<?php
			echo esc_html(
				array(
					'a_venir'     => 'Aucune partie prévue pour l\'instant.',
					'recrutement' => 'Aucune candidature en cours.',
					'historique'  => 'Pas encore de partie jouée.',
				)[ $tab ]
			);
			?>
			<a href="<?php echo esc_url( Pages::appels_url() ); ?>">Voir les appels à joueurs →</a>
		</p>
	<?php else : ?>
		<ul class="mm-list">
			<?php foreach ( $parties[ $tab ] as $c ) : ?>
				<?php
				$pid  = (int) $c->partie_id;
				$ref  = Partie::date_reference( $pid );
				$days = $ref ? (int) ceil( ( Util::timestamp( $ref ) - time() ) / DAY_IN_SECONDS ) : null;
				?>
				<li class="mm-list-item">
					<div>
						<h3><?php echo esc_html( get_the_title( Partie::scenario_id( $pid ) ) ?: get_the_title( $pid ) ); ?></h3>
						<div class="mm-muted">
							<?php if ( Partie::date_retenue( $pid ) ) : ?>
								<?php echo esc_html( Util::format_datetime( $ref ) ); ?>
								<?php if ( 'a_venir' === $tab && null !== $days && $days >= 0 ) : ?>
									— <span class="mm-countdown"><?php echo 0 === $days ? 'aujourd\'hui !' : esc_html( 'dans ' . $days . ' jour' . ( $days > 1 ? 's' : '' ) ); ?></span>
								<?php endif; ?>
							<?php else : ?>
								Date à fixer (<?php echo count( Partie::dates( $pid ) ); ?> proposée·s)
							<?php endif; ?>
							<?php if ( Partie::lieu( $pid ) ) : ?> · <?php echo esc_html( Partie::lieu( $pid ) ); ?><?php endif; ?>
						</div>
						<?php if ( 'a_venir' === $tab && ! Partie::casting_publie( $pid ) && ! \MurderManager\Forms\Questionnaire::is_filled( (int) $c->id ) && true === \MurderManager\Forms\Questionnaire::can_fill( $pid, $user_id ) ) : ?>
							<div><span class="mm-badge mm-badge-adherents">Questionnaire de casting à remplir</span></div>
						<?php endif; ?>
						<?php if ( $c->personnage_id && Partie::casting_publie( $pid ) ) : ?>
							<div>Personnage : <strong><?php echo esc_html( get_the_title( (int) $c->personnage_id ) ); ?></strong></div>
						<?php elseif ( 'recrutement' === $tab ) : ?>
							<div><?php echo esc_html( Repository::STATUTS[ $c->statut ] ); ?></div>
						<?php endif; ?>
					</div>
					<a class="mm-button" href="<?php echo esc_url( Pages::espace_url( $pid ) ); ?>">Détails</a>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
</div>
