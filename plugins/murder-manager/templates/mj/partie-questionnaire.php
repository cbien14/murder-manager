<?php
/**
 * Questionnaire de casting de la partie.
 *
 * @var int        $partie_id
 * @var string     $onglet
 * @var array|null $propre   questionnaire propre à la partie
 * @var array      $schema   questionnaire effectif
 * @var int[]      $sources  autres parties de l'utilisateur
 */

use MurderManager\Admin\FormBuilder;
use MurderManager\Front\Templates;
use MurderManager\Mj\Router;
use MurderManager\PostTypes\Partie;

defined( 'ABSPATH' ) || exit;

echo Templates::render( 'mj/entete', compact( 'partie_id', 'onglet' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
?>
<p>Seul·es les joueureuses que tu as retenu·es voient ce questionnaire, jusqu'à la publication du casting.
<?php if ( Partie::PERSOS_MASQUES === Partie::persos_visibilite( $partie_id ) ) : ?>
	Les personnages étant masqués, la question « vœux de personnages » n'est pas posée (réglable dans l'onglet « Organisation »).
<?php endif; ?>
</p>
<?php Router::form( 'form_partie', $partie_id ); ?>
	<fieldset class="mm-fieldset">
		<legend>Quel questionnaire ?</legend>
		<p class="mm-case"><label><input type="radio" name="mm_form_mode" value="inherit" <?php checked( null === $propre ); ?>> Celui du scénario (ou le questionnaire par défaut)</label></p>
		<p class="mm-case"><label><input type="radio" name="mm_form_mode" value="custom" <?php checked( null !== $propre ); ?>> Un questionnaire propre à cette partie, modifiable ci-dessous</label></p>
		<?php if ( $sources ) : ?>
			<p class="mm-case"><label><input type="radio" name="mm_form_mode" value="copy"> Une copie de celui d'une autre de mes parties :</label></p>
			<p>
				<select name="mm_form_copy_from" aria-label="Partie à copier">
					<?php foreach ( $sources as $pid ) : ?><option value="<?php echo (int) $pid; ?>"><?php echo esc_html( get_the_title( $pid ) ); ?></option><?php endforeach; ?>
				</select>
			</p>
		<?php endif; ?>
	</fieldset>
	<?php FormBuilder::builder( $schema ); ?>
	<p class="mm-muted">Modifier les questions n'efface pas les réponses déjà reçues.</p>
	<p><button type="submit" class="mm-button">Enregistrer le questionnaire</button></p>
</form>
