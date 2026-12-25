<?php
/**
 * Page publique d'une partie.
 * Surchargeable : {theme}/murder-manager/partie.php
 *
 * @var int           $partie_id
 * @var string        $annonce
 * @var int           $scenario_id
 * @var WP_Post[]     $personnages
 * @var object[]      $dates
 * @var object|null   $retenue
 * @var int           $places_max
 * @var int           $restantes
 * @var object|null   $candidature
 * @var array         $dispos
 * @var true|WP_Error $can_apply
 * @var bool          $is_mj
 * @var bool          $gere   l'utilisateur peut gérer la partie (MJ ou admin)
 * @var int           $user_id
 */

use MurderManager\Front\Templates;
use MurderManager\PostTypes\Partie;
use MurderManager\PostTypes\Personnage;
use MurderManager\PostTypes\Scenario;
use MurderManager\Recruitment\Repository;
use MurderManager\Recruitment\Service;
use MurderManager\Util;

defined( 'ABSPATH' ) || exit;

$statut       = Partie::statut( $partie_id );
$ouverte      = in_array( $statut, Service::STATUTS_CANDIDATURE, true );
$actif        = $candidature && in_array( $candidature->statut, Repository::ACTIFS, true );
$mjs          = array_map( array( Util::class, 'user_name' ), Partie::all_mj_ids( $partie_id ) );
$genres       = $scenario_id ? wp_get_post_terms( $scenario_id, Scenario::TAXONOMY, array( 'fields' => 'names' ) ) : array();
$dates_form   = $retenue ? array( $retenue ) : $dates;
?>
<div class="mm mm-partie">
	<?php echo Templates::flash_html(); // phpcs:ignore WordPress.Security.EscapeOutput ?>

	<div class="mm-partie-infos">
		<div class="mm-badges">
			<?php echo Scenario::type_badge_html( $scenario_id ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			<span class="mm-badge mm-statut-<?php echo esc_attr( $statut ); ?>"><?php echo esc_html( Partie::statut_label( $partie_id ) ); ?></span>
			<?php if ( Partie::reservee_adherents( $partie_id ) ) : ?>
				<span class="mm-badge mm-badge-adherents">Réservée aux adhérent·es</span>
			<?php endif; ?>
			<?php foreach ( $genres as $g ) : ?>
				<span class="mm-badge mm-badge-genre"><?php echo esc_html( $g ); ?></span>
			<?php endforeach; ?>
		</div>
		<?php echo Scenario::trigger_warnings_html( $scenario_id ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
		<dl class="mm-facts">
			<?php if ( $scenario_id ) : ?>
				<dt>Scénario</dt><dd><?php echo Scenario::link( $scenario_id ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				<?php if ( Scenario::get( $scenario_id, 'auteur' ) ) : ?> <small>par <?php echo esc_html( Scenario::get( $scenario_id, 'auteur' ) ); ?></small><?php endif; ?></dd>
			<?php endif; ?>
			<?php if ( $mjs ) : ?>
				<dt>MJ</dt><dd><?php echo esc_html( Util::human_list( $mjs ) ); ?></dd>
			<?php endif; ?>
			<dt><?php echo $retenue ? 'Date' : 'Dates proposées'; ?></dt>
			<dd>
				<?php if ( $retenue ) : ?>
					<strong><?php echo esc_html( Util::format_datetime( $retenue->debut ) ); ?></strong>
				<?php elseif ( $dates ) : ?>
					<ul class="mm-dates-list">
						<?php foreach ( $dates as $d ) : ?>
							<li><?php echo esc_html( Util::format_datetime( $d->debut ) ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php else : ?>
					À définir
				<?php endif; ?>
			</dd>
			<?php $lieu = Partie::lieu_pour( $partie_id, $user_id ); ?>
			<?php if ( $lieu ) : ?>
				<dt>Lieu</dt><dd><?php echo esc_html( $lieu ); ?></dd>
			<?php endif; ?>
			<?php if ( Partie::lieu( $partie_id ) && ! Partie::adresse_visible( $partie_id, $user_id ) ) : ?>
				<dt>Adresse</dt><dd class="mm-muted">communiquée aux joueureuses retenu·es</dd>
			<?php endif; ?>
			<?php if ( $scenario_id && Scenario::get( $scenario_id, 'duree' ) ) : ?>
				<dt>Durée</dt><dd><?php echo esc_html( Scenario::get( $scenario_id, 'duree' ) ); ?></dd>
			<?php endif; ?>
			<dt>Places</dt><dd><?php echo (int) $places_max; ?> joueureuses<?php echo $ouverte ? ' — <strong>' . (int) $restantes . ' disponible(s)</strong>' : ''; ?></dd>
			<?php if ( $ouverte && Partie::date_limite( $partie_id ) ) : ?>
				<dt>Candidatures jusqu'au</dt><dd><?php echo esc_html( Util::format_datetime( Partie::date_limite( $partie_id ) ) ); ?></dd>
			<?php endif; ?>
		</dl>
	</div>

	<div class="mm-annonce"><?php echo $annonce; // phpcs:ignore WordPress.Security.EscapeOutput -- contenu filtré par the_content ?></div>

	<?php if ( $scenario_id && has_excerpt( $scenario_id ) ) : ?>
		<section class="mm-section">
			<h2>L'histoire</h2>
			<p><?php echo esc_html( get_the_excerpt( $scenario_id ) ); ?></p>
		</section>
	<?php endif; ?>

	<?php echo Scenario::note_intention_html( $scenario_id ); // phpcs:ignore WordPress.Security.EscapeOutput ?>

	<?php if ( $personnages ) : ?>
		<section class="mm-section mm-personnages">
			<h2>Les personnages</h2>
			<div class="mm-grid">
				<?php foreach ( $personnages as $p ) : ?>
					<article class="mm-card mm-perso">
						<?php if ( has_post_thumbnail( $p ) ) : ?>
							<?php echo get_the_post_thumbnail( $p, 'thumbnail' ); ?>
						<?php endif; ?>
						<h3><?php echo esc_html( get_the_title( $p ) ); ?></h3>
						<?php $g = (string) get_post_meta( $p->ID, 'genre', true ); ?>
						<?php if ( $g ) : ?><p class="mm-muted"><?php echo esc_html( Personnage::genre_label( $g ) ); ?></p><?php endif; ?>
						<div class="mm-perso-pres"><?php echo wp_kses_post( wpautop( $p->post_content ) ); ?></div>
					</article>
				<?php endforeach; ?>
			</div>
		</section>
	<?php endif; ?>

	<?php
	/**
	 * Sections supplémentaires de la page partie (casting publié, etc.).
	 */
	do_action( 'mm_partie_sections', $partie_id, $candidature );
	?>

	<section class="mm-section mm-candidature" id="mm-candidature">
		<h2>Participer</h2>

		<?php if ( $is_mj ) : ?>
			<p>Tu gères cette partie. <a class="mm-button" href="<?php echo esc_url( \MurderManager\Mj\Router::partie_url( $partie_id, 'candidatures' ) ); ?>">Gérer les candidatures</a></p>

		<?php elseif ( ! $user_id ) : ?>
			<p>Connecte-toi pour t'inscrire et indiquer tes disponibilités.</p>
			<p class="mm-login-buttons">
				<a class="mm-button" href="<?php echo esc_url( wp_login_url( get_permalink( $partie_id ) ) ); ?>">Se connecter</a>
				<?php do_action( 'mm_login_buttons', get_permalink( $partie_id ) ); ?>
			</p>

		<?php else : ?>
			<?php if ( $gere ) : ?>
				<p class="mm-muted">Tu peux aussi <a href="<?php echo esc_url( \MurderManager\Mj\Router::partie_url( $partie_id, 'candidatures' ) ); ?>">gérer cette partie</a> en tant qu'admin.</p>
			<?php endif; ?>
			<?php if ( $actif ) : ?>
				<p class="mm-statut-cand">Ta candidature : <strong><?php echo esc_html( Repository::STATUTS[ $candidature->statut ] ); ?></strong></p>
			<?php elseif ( $candidature && Repository::STATUT_DESISTE === $candidature->statut ) : ?>
				<p class="mm-muted">Tu as retiré ta candidature. Tu peux t'inscrire à nouveau tant que l'appel est ouvert.</p>
			<?php endif; ?>

			<?php if ( true === $can_apply ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mm-form">
					<?php wp_nonce_field( 'mm_apply_' . $partie_id ); ?>
					<input type="hidden" name="action" value="mm_apply">
					<input type="hidden" name="partie" value="<?php echo (int) $partie_id; ?>">

					<?php if ( $dates_form ) : ?>
						<fieldset class="mm-fieldset">
							<legend><?php echo $retenue ? 'Confirme ta disponibilité' : 'Tes disponibilités'; ?></legend>
							<table class="mm-dispo-table">
								<?php foreach ( $dates_form as $d ) : ?>
									<?php $current = $dispos[ (int) $d->id ] ?? ''; ?>
									<tr>
										<th scope="row"><?php echo esc_html( Util::format_datetime( $d->debut ) ); ?></th>
										<?php foreach ( Repository::DISPOS as $value => $label ) : ?>
											<?php if ( $retenue && Repository::DISPO_NON === $value ) { continue; } ?>
											<td>
												<label class="mm-radio mm-radio-<?php echo esc_attr( $value ); ?>">
													<input type="radio" name="dispo[<?php echo (int) $d->id; ?>]" value="<?php echo esc_attr( $value ); ?>" <?php checked( $current, $value ); ?> required>
													<span><?php echo esc_html( $label ); ?></span>
												</label>
											</td>
										<?php endforeach; ?>
									</tr>
								<?php endforeach; ?>
							</table>
						</fieldset>
					<?php endif; ?>

					<?php
					/**
					 * Champs supplémentaires du formulaire de candidature.
					 */
					do_action( 'mm_candidature_form_fields', $partie_id, $actif ? $candidature : null );
					?>
					<?php $questions = \MurderManager\Forms\Questionnaire::schema_candidature( $partie_id, $actif ? $candidature : null ); ?>
					<?php if ( $questions ) : ?>
						<?php \MurderManager\Forms\Renderer::fieldset( $partie_id, $questions, $actif ? \MurderManager\Forms\FormSchema::responses( (int) $candidature->id ) : array() ); ?>
						<p class="mm-muted">Les MJ choisissent les joueureuses aussi d'après ce questionnaire.</p>
					<?php elseif ( ! Partie::questionnaire_a_la_candidature( $partie_id ) ) : ?>
						<p class="mm-muted">Si les MJ te retiennent, tu rempliras ensuite un questionnaire de casting pour les aider à te trouver un rôle.</p>
					<?php endif; ?>

					<p>
						<label for="mm-commentaire">Un mot pour les MJ (contraintes, envies…)</label>
						<textarea id="mm-commentaire" name="commentaire" rows="3"><?php echo esc_textarea( $actif ? (string) $candidature->commentaire : '' ); ?></textarea>
					</p>
					<p><button type="submit" class="mm-button"><?php echo $actif ? 'Mettre à jour ma candidature' : 'Je m\'inscris'; ?></button></p>
				</form>
			<?php elseif ( ! $actif ) : ?>
				<p class="mm-notice mm-notice-error"><?php echo esc_html( $can_apply->get_error_message() ); ?></p>
			<?php endif; ?>

			<?php if ( $actif && ! in_array( $statut, array( Partie::STATUT_JOUEE, Partie::STATUT_ANNULEE ), true ) ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mm-withdraw" onsubmit="return confirm('Retirer ta candidature ?');">
					<?php wp_nonce_field( 'mm_withdraw_' . $partie_id ); ?>
					<input type="hidden" name="action" value="mm_withdraw">
					<input type="hidden" name="partie" value="<?php echo (int) $partie_id; ?>">
					<button type="submit" class="mm-button mm-button-secondary">Me désister</button>
				</form>
			<?php endif; ?>
		<?php endif; ?>
	</section>
</div>
