<?php
/**
 * Créer ou modifier un personnage.
 *
 * @var int $scenario_id
 * @var int $personnage_id 0 = nouveau
 */

use MurderManager\Mj\Router;
use MurderManager\PostTypes\Personnage;
use MurderManager\PostTypes\Scenario;
use MurderManager\Util;

defined( 'ABSPATH' ) || exit;

$post  = $personnage_id ? get_post( $personnage_id ) : null;
$genre = (string) Router::old( 'genre', $personnage_id ? get_post_meta( $personnage_id, 'genre', true ) : '' );
?>
<p><a href="<?php echo esc_url( Router::scenario_url( $scenario_id ) . '#mm-personnages' ); ?>">← <?php echo esc_html( get_the_title( $scenario_id ) ); ?></a></p>
<h2><?php echo $post ? esc_html( get_the_title( $post ) ) : 'Nouveau personnage'; ?></h2>
<?php Router::form( 'perso_save', $personnage_id ); ?>
	<input type="hidden" name="scenario" value="<?php echo (int) $scenario_id; ?>">
	<p><label for="mm_p_nom">Nom</label><input type="text" id="mm_p_nom" name="mm_data[nom]" required value="<?php echo esc_attr( Router::old( 'nom', $post->post_title ?? '' ) ); ?>"></p>
	<p>
		<label for="mm_p_genre">Genre</label>
		<select id="mm_p_genre" name="mm_data[genre]">
			<?php foreach ( Personnage::GENRES as $value => $label ) : ?><option value="<?php echo esc_attr( $value ); ?>" <?php selected( $genre, $value ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?>
		</select>
	</p>
	<p>
		<label for="mm_p_pres">Présentation</label>
		<textarea id="mm_p_pres" name="mm_data[presentation]" rows="6"><?php echo esc_textarea( Router::old( 'presentation', Util::texte_input( $post->post_content ?? '' ) ) ); ?></textarea>
		<span class="mm-help">Montrée aux joueureuses selon les réglages de chaque partie : n'y mets aucun secret. La fiche secrète s'ajoute dans les documents de la partie.</span>
	</p>
	<p><label for="mm_p_ordre">Position dans la liste</label><input type="number" min="0" max="999" id="mm_p_ordre" name="mm_data[ordre]" value="<?php echo esc_attr( (string) Router::old( 'ordre', $post ? $post->menu_order : count( Scenario::personnages( $scenario_id ) ) ) ); ?>"></p>
	<p>
		<label for="mm_p_image">Portrait</label>
		<?php echo $post ? get_the_post_thumbnail( $post, 'thumbnail' ) : ''; ?>
		<input type="file" id="mm_p_image" name="image" accept=".jpg,.jpeg,.png,.webp">
	</p>
	<p><button type="submit" class="mm-button">Enregistrer</button></p>
</form>
