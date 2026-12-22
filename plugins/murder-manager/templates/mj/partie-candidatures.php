<?php
/**
 * Candidats × dates, choix de la date et des joueurs.
 *
 * @var int      $partie_id
 * @var string   $onglet
 * @var object[] $cands
 * @var object[] $dates
 * @var array    $totals
 * @var int|null $best
 * @var array    $schema questionnaire, si les MJ le demandent dès la candidature
 */

use MurderManager\Forms\FormSchema;
use MurderManager\Forms\Questionnaire;
use MurderManager\Forms\Validator;
use MurderManager\Front\Templates;
use MurderManager\HelloAsso\Billetterie;
use MurderManager\HelloAsso\Contributions;
use MurderManager\Mj\Router;
use MurderManager\PostTypes\Partie;
use MurderManager\Recruitment\Repository;
use MurderManager\Recruitment\Service;
use MurderManager\Util;

defined( 'ABSPATH' ) || exit;

$retenue = (int) get_post_meta( $partie_id, 'date_retenue_id', true );
$prix    = 'ouverte' === Billetterie::etat( $partie_id );
$admin   = \MurderManager\Roles::is_admin( get_current_user_id() );
$finie   = in_array( Partie::statut( $partie_id ), array( Partie::STATUT_JOUEE, Partie::STATUT_ANNULEE ), true );
echo Templates::render( 'mj/entete', compact( 'partie_id', 'onglet' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
?>
<section class="mm-section">
	<h3>Dates</h3>
	<?php if ( ! $dates ) : ?>
		<p class="mm-muted">Aucune date proposée : ajoutes-en dans l'onglet « Organisation ».</p>
	<?php endif; ?>
	<ul class="mm-list">
		<?php foreach ( $dates as $d ) : ?>
			<?php $did = (int) $d->id; ?>
			<li class="mm-list-item<?php echo $did === $retenue ? ' mm-date-retenue' : ''; ?>">
				<div>
					<strong><?php echo esc_html( Util::format_datetime( $d->debut ) ); ?></strong>
					<?php if ( $did === $retenue ) : ?><span class="mm-badge mm-statut-appel">Date retenue</span><?php elseif ( ! $retenue && $did === $best && $cands ) : ?><span class="mm-badge">La plus favorable</span><?php endif; ?>
					<div class="mm-muted"><?php echo (int) $totals[ $did ]['oui']; ?> oui · <?php echo (int) $totals[ $did ]['peut_etre']; ?> peut-être</div>
				</div>
				<?php
				if ( $did !== $retenue && ! $finie ) {
					Router::bouton( 'date_fixer', $partie_id, 'Fixer cette date', array( 'date' => $did ), $did === $best ? '' : 'mm-button-light', 'Fixer cette date ? Les candidat·es indisponibles passeront en liste d\'attente et tout le monde sera prévenu.' );
				}
				?>
			</li>
		<?php endforeach; ?>
	</ul>
</section>

<section class="mm-section">
	<h3>Joueureuses</h3>
	<?php if ( $prix ) : ?>
		<?php $retenus = array_filter( $cands, static fn( $c ) => Repository::STATUT_RETENU === $c->statut ); ?>
		<p>PAF : <?php echo count( array_filter( $retenus, static fn( $c ) => Contributions::est_paye( (int) $c->id ) ) ); ?> / <?php echo count( $retenus ); ?> joueureuse(s) retenu·e(s) ont payé.</p>
		<?php $lu = (string) get_post_meta( $partie_id, 'billet_lu', true ); ?>
		<p class="mm-muted">
			<?php echo esc_html( $lu ? 'Paiements vérifiés le ' . Util::format_datetime( $lu ) . '.' : 'Paiements jamais vérifiés.' ); ?>
			<?php if ( ! $finie ) : ?>Le site les vérifie seul à chaque achat et toutes les heures.<?php endif; ?>
		</p>
		<?php Router::bouton( 'paiements_verifier', $partie_id, 'Vérifier les paiements', array(), 'mm-button-small mm-button-light' ); ?>
	<?php endif; ?>
	<?php if ( ! $cands ) : ?>
		<p class="mm-muted">Aucune candidature pour l'instant.</p>
	<?php else : ?>
		<div class="mm-defile">
		<table class="mm-table mm-empilable">
			<thead>
				<tr>
					<th>Joueureuse</th><th>Statut</th>
					<?php foreach ( $dates as $d ) : ?><th><?php echo esc_html( Util::format_datetime( $d->debut, 'D j M' ) ); ?></th><?php endforeach; ?>
					<th>Infos</th><?php if ( $prix ) : ?><th>PAF</th><?php endif; ?><th>Actions</th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $cands as $c ) : ?>
				<?php $dispos = Repository::dispos( (int) $c->id ); ?>
				<tr class="mm-cand-<?php echo esc_attr( $c->statut ); ?>">
					<td data-label="Joueureuse"><strong><?php echo esc_html( Repository::display_name( $c ) ); ?></strong></td>
					<td data-label="Statut"><?php echo esc_html( Repository::STATUTS[ $c->statut ] ?? $c->statut ); ?></td>
					<?php foreach ( $dates as $d ) : ?>
						<?php $r = $dispos[ (int) $d->id ] ?? ''; ?>
						<td data-label="<?php echo esc_attr( Util::format_datetime( $d->debut, 'D j M' ) ); ?>" class="mm-dispo-<?php echo esc_attr( $r ?: 'vide' ); ?>"><?php echo esc_html( $r ? Repository::DISPOS[ $r ] : '?' ); ?></td>
					<?php endforeach; ?>
					<td data-label="Infos">
						<?php echo wp_kses_post( implode( '<br>', Service::infos( $c ) ) ?: ( $schema ? '' : '—' ) ); ?>
						<?php if ( $schema ) : ?>
							<?php $rep = FormSchema::responses( (int) $c->id ); ?>
							<?php if ( ! $rep && ! Questionnaire::is_filled( (int) $c->id ) ) : ?>
								<div class="mm-warn">Questionnaire non rempli</div>
							<?php elseif ( $rep ) : ?>
								<details class="mm-reponses">
									<summary>Ses réponses</summary>
									<dl class="mm-facts">
										<?php foreach ( $schema as $f ) : ?>
											<?php if ( isset( $rep[ $f['id'] ] ) ) : ?>
												<dt><?php echo esc_html( $f['label'] ); ?></dt><dd><?php echo esc_html( Validator::format( $f, $rep[ $f['id'] ] ) ); ?></dd>
											<?php endif; ?>
										<?php endforeach; ?>
									</dl>
								</details>
							<?php endif; ?>
						<?php endif; ?>
					</td>
					<?php if ( $prix ) : ?>
						<?php $paie = Contributions::pour( (int) $c->id ); ?>
						<td data-label="PAF">
							<?php if ( Repository::STATUT_RETENU === $c->statut || $paie ) : ?>
								<?php echo esc_html( Contributions::libelle( $paie ) ); ?>
								<?php if ( Contributions::doit_payer( $c ) ) : ?>
									<div class="mm-actions">
										<?php if ( $admin ) : ?><?php Router::bouton( 'paiement_liquide', $partie_id, 'PAF payé hors HelloAsso', array( 'cand' => $c->id ), 'mm-button-small mm-button-light', 'Noter que cette personne a payé son PAF autrement que par HelloAsso ?' ); ?><?php endif; ?>
										<?php if ( $c->user_id ) : ?><?php Router::bouton( 'paiement_relance', $partie_id, 'Relancer', array( 'cand' => $c->id ), 'mm-button-small mm-button-light' ); ?><?php endif; ?>
									</div>
								<?php elseif ( $admin && $paie && Contributions::A_REMBOURSER === $paie->statut ) : ?>
									<?php Router::bouton( 'paiement_rembourse', $partie_id, 'Remboursé', array( 'paiement' => $paie->id ), 'mm-button-small mm-button-light' ); ?>
								<?php elseif ( $paie && Contributions::A_REMBOURSER === $paie->statut ) : ?>
									<div class="mm-muted">Un admin le rembourse.</div>
								<?php endif; ?>
							<?php else : ?>—<?php endif; ?>
						</td>
					<?php endif; ?>
					<td data-label="Actions">
						<?php if ( ! $finie ) : ?>
							<div class="mm-actions">
							<?php foreach ( Service::actions_possibles( $c ) as $statut => $label ) : ?>
								<?php Router::bouton( 'cand_statut', $partie_id, $label, array( 'cand' => $c->id, 'statut' => $statut ), 'mm-button-small' . ( Repository::STATUT_RETENU === $statut ? '' : ' mm-button-light' ), Repository::STATUT_REFUSE === $statut ? 'Refuser cette candidature ? La personne sera prévenue par e-mail.' : '' ); ?>
							<?php endforeach; ?>
							</div>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		</div>
	<?php endif; ?>
</section>

<?php if ( ! $finie ) : ?>
	<section class="mm-section">
		<h3>Ajouter un·e joueureuse toi-même</h3>
		<?php Router::form( 'joueur_ajouter', $partie_id ); ?>
			<p>
				<label for="mm_joueur">Membre</label>
				<input type="text" id="mm_joueur" name="membre" required placeholder="Nom exact sur le site, ou adresse e-mail">
			</p>
			<p class="mm-case"><label><input type="checkbox" name="retenir" value="1" checked> Le retenir directement</label></p>
			<p><button type="submit" class="mm-button mm-button-light">Ajouter</button></p>
		</form>
	</section>
<?php endif; ?>
