<?php
/**
 * Réponses des joueurs retenus et attribution des personnages.
 *
 * @var int            $partie_id
 * @var int            $user_id
 * @var string         $onglet
 * @var object[]       $retenus
 * @var int[]          $persos
 * @var array          $schema
 * @var array|null     $suggest  proposition automatique (candidature => personnage)
 */

use MurderManager\Casting\Service as Casting;
use MurderManager\Forms\FormSchema;
use MurderManager\Forms\Questionnaire;
use MurderManager\Forms\Validator;
use MurderManager\Front\Templates;
use MurderManager\Mj\Router;
use MurderManager\PostTypes\Partie;
use MurderManager\Recruitment\Repository;
use MurderManager\Roles;

defined( 'ABSPATH' ) || exit;

$publie = Partie::casting_publie( $partie_id );
$sid    = Partie::scenario_id( $partie_id );
$sans   = $publie ? array() : Casting::sans_reponse( $partie_id );
$choisi = static fn( $c ) => $suggest ? (int) ( $suggest[ (int) $c->id ] ?? 0 ) : (int) $c->personnage_id;
$libres = array_diff( $persos, array_map( $choisi, $retenus ) );
echo Templates::render( 'mj/entete', compact( 'partie_id', 'onglet' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
?>
<p>
	<?php echo count( $retenus ); ?> joueureuse(s) retenu·e(s) · <?php echo count( $persos ); ?> personnage(s) dans le scénario
	<?php if ( $publie ) : ?><span class="mm-badge mm-statut-casting">Casting publié</span><?php endif; ?>
	<?php if ( $sid ) : ?>· <a href="<?php echo esc_url( Router::scenario_url( $sid ) . '#mm-personnages' ); ?>"><?php echo Roles::can_edit_scenario( $user_id, $sid ) ? 'Gérer les personnages' : 'Voir les personnages'; ?></a><?php endif; ?>
</p>

<?php if ( $sans ) : ?>
	<div class="mm-notice">
		<p><?php echo count( $sans ); ?> joueureuse(s) retenu·e(s) n'ont pas encore rempli le questionnaire.</p>
		<?php Router::bouton( 'casting_rappel', $partie_id, 'Leur envoyer un rappel' ); ?>
	</div>
<?php endif; ?>
<?php if ( $suggest ) : ?>
	<p class="mm-notice">Voici une proposition d'après les vœux : vérifie-la, puis enregistre.</p>
<?php endif; ?>

<?php if ( ! $retenus ) : ?>
	<p class="mm-muted">Retiens d'abord des joueureuses dans l'onglet <a href="<?php echo esc_url( Router::partie_url( $partie_id, 'candidatures' ) ); ?>">Candidatures</a>.</p>
<?php else : ?>
	<?php if ( count( $persos ) < count( $retenus ) ) : ?>
		<p class="mm-notice mm-notice-error">Il y a moins de personnages que de joueureuses retenu·es : complète le scénario avant de publier le casting.</p>
	<?php endif; ?>
	<?php Router::form( 'casting', $partie_id ); ?>
		<?php foreach ( $retenus as $c ) : ?>
			<?php
			$cid    = (int) $c->id;
			$voeux  = Casting::voeux( $partie_id, $cid );
			$actuel = $choisi( $c );
			$rep    = FormSchema::responses( $cid );
			?>
			<div class="mm-card mm-cast">
				<h3><?php echo esc_html( Repository::display_name( $c ) ); ?></h3>
				<?php if ( ! Questionnaire::is_filled( $cid ) ) : ?><p class="mm-warn">Questionnaire non rempli</p><?php endif; ?>
				<p>
					<label for="mm-cast-<?php echo (int) $cid; ?>">Personnage</label>
					<select name="cast[<?php echo (int) $cid; ?>]" id="mm-cast-<?php echo (int) $cid; ?>" class="mm-cast-select">
						<option value="0">— Aucun —</option>
						<?php foreach ( $persos as $pid ) : ?>
							<?php $rang = Casting::rang( $voeux, $pid ); ?>
							<option value="<?php echo (int) $pid; ?>" <?php selected( $actuel, $pid ); ?>><?php echo esc_html( get_the_title( $pid ) . ( is_int( $rang ) ? " (vœu n°$rang)" : ( 'evite' === $rang ? ' (à éviter !)' : '' ) ) ); ?></option>
						<?php endforeach; ?>
					</select>
				</p>
				<?php if ( $voeux['choix'] ) : ?><p><strong>Vœux :</strong> <?php echo esc_html( implode( ', ', array_map( 'get_the_title', $voeux['choix'] ) ) ); ?></p><?php endif; ?>
				<?php if ( $voeux['eviter'] ) : ?><p class="mm-warn">À éviter : <?php echo esc_html( implode( ', ', array_map( 'get_the_title', $voeux['eviter'] ) ) ); ?></p><?php endif; ?>
				<?php if ( $rep || $c->commentaire ) : ?>
					<details>
						<summary>Ses réponses</summary>
						<dl class="mm-facts">
							<?php foreach ( $schema as $f ) : ?>
								<?php if ( 'voeux' !== $f['type'] && isset( $rep[ $f['id'] ] ) ) : ?>
									<dt><?php echo esc_html( $f['label'] ); ?></dt><dd><?php echo esc_html( Validator::format( $f, $rep[ $f['id'] ] ) ); ?></dd>
								<?php endif; ?>
							<?php endforeach; ?>
							<?php if ( $c->commentaire ) : ?><dt>Mot laissé en candidatant</dt><dd><?php echo esc_html( $c->commentaire ); ?></dd><?php endif; ?>
						</dl>
					</details>
				<?php endif; ?>
			</div>
		<?php endforeach; ?>
		<?php if ( $libres ) : ?>
			<p><strong>Personnages non attribués :</strong> <?php echo esc_html( implode( ', ', array_map( 'get_the_title', $libres ) ) ); ?></p>
		<?php endif; ?>
		<div class="mm-actions">
			<button type="submit" class="mm-button mm-button-light">Enregistrer sans prévenir</button>
			<button type="submit" class="mm-button" name="publier" value="1" onclick="return confirm('Publier le casting et prévenir chaque joueureuse de son personnage ?');"><?php echo $publie ? 'Enregistrer et renvoyer les personnages' : 'Publier le casting'; ?></button>
			<a class="mm-button mm-button-light" href="<?php echo esc_url( add_query_arg( 'proposition', 1, Router::partie_url( $partie_id, 'casting' ) ) ); ?>">Proposition automatique</a>
		</div>
	</form>
<?php endif; ?>
