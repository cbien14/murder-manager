<?php
/**
 * J'organise : mes parties et mes scénarios.
 *
 * @var int               $user_id
 * @var int[]             $en_cours
 * @var int[]             $finies
 * @var array<int,string> $scenarios   id => auteur|partage|lecture
 * @var int               $nb_annonces
 * @var bool              $peut_creer
 */

use MurderManager\Mj\Router;
use MurderManager\PostTypes\Partie;
use MurderManager\PostTypes\Scenario;
use MurderManager\Recruitment\Repository;
use MurderManager\Util;

defined( 'ABSPATH' ) || exit;

$acces = array(
	'auteur'  => 'Ton scénario',
	'partage' => 'Partagé avec toi',
	'lecture' => 'Lecture seule (co-MJ)',
);
?>
<?php if ( $peut_creer ) : ?>
	<p><a class="mm-button" href="<?php echo esc_url( Router::url( 'nouvelle' ) ); ?>">Proposer une partie</a></p>
<?php else : ?>
	<p class="mm-notice">Seul·es les adhérent·es de l'association peuvent proposer une partie.</p>
<?php endif; ?>

<?php if ( $nb_annonces ) : ?>
	<p class="mm-notice"><?php echo (int) $nb_annonces; ?> de tes annonces Discord peuvent devenir une partie sur le site. <a href="<?php echo esc_url( Router::url( 'annonces' ) ); ?>">Les relire</a></p>
<?php endif; ?>

<section class="mm-section">
	<h2>Mes parties</h2>
	<?php if ( ! $en_cours ) : ?>
		<p class="mm-muted">Tu n'organises aucune partie en ce moment.</p>
	<?php endif; ?>
	<ul class="mm-list">
		<?php foreach ( $en_cours as $pid ) : ?>
			<?php
			$ref       = Partie::date_reference( $pid );
			$nouvelles = Repository::count( $pid, Repository::STATUT_CANDIDAT );
			?>
			<li class="mm-list-item">
				<div>
					<h3><a href="<?php echo esc_url( Router::partie_url( $pid ) ); ?>"><?php echo esc_html( get_the_title( $pid ) ); ?></a></h3>
					<span class="mm-badge mm-statut-<?php echo esc_attr( Partie::statut( $pid ) ); ?>"><?php echo esc_html( Partie::statut_label( $pid ) ); ?></span>
					<?php if ( get_post_meta( $pid, 'validation_demandee', true ) ) : ?><span class="mm-badge mm-badge-adherents">En attente de validation</span><?php endif; ?>
					<div class="mm-muted">
						<?php echo $ref ? esc_html( ( Partie::date_retenue( $pid ) ? '' : 'À partir du ' ) . Util::format_datetime( $ref ) ) : 'Pas encore de date'; ?>
						· <?php echo (int) Repository::count( $pid, Repository::STATUT_RETENU ); ?> / <?php echo (int) Partie::places_max( $pid ); ?> retenu·es
						<?php if ( $nouvelles ) : ?>· <strong><?php echo (int) $nouvelles; ?> candidature(s) à traiter</strong><?php endif; ?>
					</div>
				</div>
				<a class="mm-button" href="<?php echo esc_url( Router::partie_url( $pid, $nouvelles ? 'candidatures' : '' ) ); ?>">Gérer</a>
			</li>
		<?php endforeach; ?>
	</ul>
</section>

<section class="mm-section">
	<h2>Mes scénarios</h2>
	<?php if ( ! $scenarios ) : ?>
		<p class="mm-muted">Aucun scénario. Les personnages de tes scénarios ne sont visibles que par toi et les MJ que tu choisis.</p>
	<?php endif; ?>
	<ul class="mm-list">
		<?php foreach ( $scenarios as $sid => $type ) : ?>
			<li class="mm-list-item">
				<div>
					<h3><a href="<?php echo esc_url( Router::scenario_url( $sid ) ); ?>"><?php echo esc_html( get_the_title( $sid ) ); ?></a></h3>
					<div class="mm-muted"><?php echo esc_html( $acces[ $type ] ); ?> · <?php echo count( Scenario::personnages( $sid ) ); ?> personnage(s)</div>
				</div>
				<a class="mm-button mm-button-light" href="<?php echo esc_url( Router::scenario_url( $sid ) ); ?>"><?php echo 'lecture' === $type ? 'Lire' : 'Modifier'; ?></a>
			</li>
		<?php endforeach; ?>
	</ul>
	<?php if ( $peut_creer ) : ?>
		<p><a class="mm-button mm-button-light" href="<?php echo esc_url( Router::scenario_url() ); ?>">Nouveau scénario</a></p>
	<?php endif; ?>
</section>

<?php if ( $finies ) : ?>
	<section class="mm-section">
		<h2>Parties passées</h2>
		<ul class="mm-list">
			<?php foreach ( $finies as $pid ) : ?>
				<li class="mm-list-item">
					<div>
						<h3><?php echo esc_html( get_the_title( $pid ) ); ?></h3>
						<span class="mm-badge mm-statut-<?php echo esc_attr( Partie::statut( $pid ) ); ?>"><?php echo esc_html( Partie::statut_label( $pid ) ); ?></span>
					</div>
					<a class="mm-button mm-button-light" href="<?php echo esc_url( Router::partie_url( $pid ) ); ?>">Revoir</a>
				</li>
			<?php endforeach; ?>
		</ul>
	</section>
<?php endif; ?>
