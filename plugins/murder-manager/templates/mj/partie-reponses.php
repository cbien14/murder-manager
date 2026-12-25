<?php
/**
 * Réponses au questionnaire, par joueureuse ou par question.
 *
 * @var int      $partie_id
 * @var string   $onglet
 * @var object[] $cands  candidatures actives
 * @var array    $schema
 * @var string   $vue    joueur|question
 */

use MurderManager\Forms\FormSchema;
use MurderManager\Forms\Questionnaire;
use MurderManager\Forms\Validator;
use MurderManager\Front\Templates;
use MurderManager\Mj\Router;
use MurderManager\Recruitment\Repository;

defined( 'ABSPATH' ) || exit;

$base = Router::partie_url( $partie_id, 'reponses' );
$reps = array();
foreach ( $cands as $c ) {
	$reps[ (int) $c->id ] = FormSchema::responses( (int) $c->id );
}
$avec_mot = array_filter( $cands, static fn( $c ) => '' !== (string) $c->commentaire );
echo Templates::render( 'mj/entete', compact( 'partie_id', 'onglet' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
?>
<?php if ( ! $cands ) : ?>
	<p class="mm-muted">Aucune candidature pour l'instant.</p>
<?php else : ?>
	<nav class="mm-filtre-types" aria-label="Présentation des réponses">
		<a href="<?php echo esc_url( $base ); ?>"<?php echo 'joueur' === $vue ? ' aria-current="page"' : ''; ?>>Par joueureuse</a>
		<a href="<?php echo esc_url( add_query_arg( 'vue', 'question', $base ) ); ?>"<?php echo 'question' === $vue ? ' aria-current="page"' : ''; ?>>Par question</a>
	</nav>

	<?php if ( 'joueur' === $vue ) : ?>
		<?php foreach ( $cands as $c ) : ?>
			<?php $cid = (int) $c->id; ?>
			<div class="mm-card mm-reponses-carte" id="mm-rep-<?php echo $cid; ?>">
				<h3>
					<?php echo esc_html( Repository::display_name( $c ) ); ?>
					<span class="mm-badge mm-cand-<?php echo esc_attr( $c->statut ); ?>"><?php echo esc_html( Repository::STATUTS[ $c->statut ] ?? $c->statut ); ?></span>
				</h3>
				<?php if ( ! Questionnaire::is_filled( $cid ) ) : ?><p class="mm-warn">Questionnaire non rempli</p><?php endif; ?>
				<?php echo Templates::render( 'mj/reponses-liste', array( 'schema' => $schema, 'rep' => $reps[ $cid ], 'c' => $c, 'voeux' => true ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			</div>
		<?php endforeach; ?>
	<?php else : ?>
		<?php foreach ( $schema as $f ) : ?>
			<section class="mm-section mm-reponses-question">
				<h3><?php echo esc_html( $f['label'] ); ?></h3>
				<dl class="mm-reponses-liste">
					<?php foreach ( $cands as $c ) : ?>
						<dt><?php echo esc_html( Repository::display_name( $c ) ); ?></dt>
						<dd><?php echo Validator::format_html( $f, $reps[ (int) $c->id ][ $f['id'] ] ?? null ); // phpcs:ignore WordPress.Security.EscapeOutput ?></dd>
					<?php endforeach; ?>
				</dl>
			</section>
		<?php endforeach; ?>
		<?php if ( $avec_mot ) : ?>
			<section class="mm-section mm-reponses-question">
				<h3>Mot laissé à l'inscription</h3>
				<dl class="mm-reponses-liste">
					<?php foreach ( $avec_mot as $c ) : ?>
						<dt><?php echo esc_html( Repository::display_name( $c ) ); ?></dt>
						<dd><?php echo nl2br( esc_html( $c->commentaire ) ); ?></dd>
					<?php endforeach; ?>
				</dl>
			</section>
		<?php endif; ?>
	<?php endif; ?>
<?php endif; ?>
