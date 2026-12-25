<?php
/**
 * Mes annonces Discord à transformer en parties.
 *
 * @var int      $user_id
 * @var object[] $imports  annonces de la page affichée
 * @var int      $total    nombre total d'annonces à relire
 * @var int      $page
 * @var int      $pages
 */

use MurderManager\Mj\Router;
use MurderManager\Roles;
use MurderManager\PostTypes\Scenario;
use MurderManager\Util;

defined( 'ABSPATH' ) || exit;

$scenarios  = Scenario::utilisables_par( $user_id );
$peut_creer = Roles::can_propose( $user_id );
$pagination = $pages > 1 ? paginate_links(
	array(
		'base'      => add_query_arg( 'mm_page', '%#%', Router::url( 'annonces' ) ),
		'format'    => '',
		'current'   => $page,
		'total'     => $pages,
		'prev_text' => '← Précédentes',
		'next_text' => 'Suivantes →',
	)
) : '';
?>
<p><a href="<?php echo esc_url( Router::url() ); ?>">← J'organise</a></p>
<h2>Mes annonces Discord</h2>
<?php if ( $peut_creer ) : ?>
	<p>Vérifie ce qui a été deviné, puis crée la partie : les réactions déjà posées sur le message deviennent des candidatures.</p>
<?php else : ?>
	<p class="mm-notice">Seul·es les adhérent·es peuvent proposer une partie sur le site : tes annonces Discord ne peuvent pas être transformées en partie. Adhère à l'association pour le faire, ou ignore-les.</p>
<?php endif; ?>
<?php if ( ! $imports ) : ?>
	<p class="mm-muted">Rien à relire. Seules les annonces écrites avec le compte Discord relié au tien apparaissent ici.</p>
<?php else : ?>
	<p><strong><?php echo (int) $total; ?> annonce(s) à relire</strong><?php echo $pages > 1 ? esc_html( sprintf( ', page %d sur %d', $page, $pages ) ) : ''; ?>.</p>
	<?php Router::form( 'import_ignorer_tout', 0, 'mm-form-ligne mm-form-bouton', 'Ignorer ces annonces ? Elles ne te seront plus proposées.' ); ?>
		<label for="mm_i_avant">Ignorer les annonces postées avant le</label>
		<input type="date" id="mm_i_avant" name="avant">
		<button type="submit" class="mm-button mm-button-small mm-button-light">Ignorer</button>
		<span class="mm-help">Date vide : toutes tes annonces à relire.</span>
	</form>
	<?php if ( $pagination ) : ?><nav class="mm-pagination" aria-label="Pages d'annonces"><?php echo wp_kses_post( $pagination ); ?></nav><?php endif; ?>
<?php endif; ?>
<?php foreach ( $imports as $imp ) : ?>
	<?php
	$iid   = (int) $imp->id;
	$d     = json_decode( (string) $imp->donnees_json, true ) ?: array();
	$dates = (array) ( $d['dates'] ?? array() );
	?>
	<article class="mm-card mm-annonce-discord">
		<h3>Message du <?php echo esc_html( Util::format_datetime( $imp->poste_le ) ); ?></h3>
		<blockquote><?php echo nl2br( esc_html( $imp->contenu ) ); ?></blockquote>
		<?php if ( $peut_creer ) : ?>
		<?php Router::form( 'import_convertir', $iid ); ?>
			<?php if ( $scenarios ) : ?>
				<p>
					<label for="mm_i_s<?php echo (int) $iid; ?>">Scénario</label>
					<select id="mm_i_s<?php echo (int) $iid; ?>" name="mm_data[scenario_id]">
						<option value="0">— Nouveau scénario (titre ci-dessous) —</option>
						<?php foreach ( $scenarios as $s ) : ?><option value="<?php echo (int) $s->ID; ?>" <?php selected( (int) ( $d['scenario_id'] ?? 0 ), $s->ID ); ?>><?php echo esc_html( get_the_title( $s ) ); ?></option><?php endforeach; ?>
					</select>
				</p>
			<?php endif; ?>
			<p><label for="mm_i_n<?php echo (int) $iid; ?>"><?php echo $scenarios ? 'Ou titre d\'un nouveau scénario' : 'Titre du scénario'; ?></label><input type="text" id="mm_i_n<?php echo (int) $iid; ?>" name="mm_data[nouveau_scenario]" <?php echo $scenarios ? '' : 'required'; ?>></p>
			<p><label for="mm_i_y<?php echo (int) $iid; ?>">Type de jeu du nouveau scénario</label><?php echo Scenario::type_select( 0, 'mm_i_y' . $iid, '', (string) ( $d['type_jeu'] ?? '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?></p>
			<p><label for="mm_i_t<?php echo (int) $iid; ?>">Titre de la partie</label><input type="text" id="mm_i_t<?php echo (int) $iid; ?>" name="mm_data[titre]" value="<?php echo esc_attr( (string) ( $d['titre'] ?? '' ) ); ?>"></p>
			<fieldset class="mm-fieldset">
				<legend>Dates</legend>
				<?php foreach ( array_pad( $dates, max( 1, count( $dates ) ) + 1, '' ) as $n => $date ) : ?>
					<p><input type="datetime-local" name="mm_data[dates][]" aria-label="Date <?php echo (int) $n + 1; ?>" value="<?php echo esc_attr( Util::mysql_to_input( $date ) ); ?>"></p>
				<?php endforeach; ?>
				<span class="mm-help">Une seule date = date fixée. Une date passée = partie déjà jouée, rangée dans l'historique.</span>
			</fieldset>
			<p><label for="mm_i_l<?php echo (int) $iid; ?>">Lieu</label><input type="text" id="mm_i_l<?php echo (int) $iid; ?>" name="mm_data[lieu]" value="<?php echo esc_attr( (string) ( $d['lieu'] ?? '' ) ); ?>"></p>
			<p><label for="mm_i_p<?php echo (int) $iid; ?>">Places</label><input type="number" min="0" max="200" id="mm_i_p<?php echo (int) $iid; ?>" name="mm_data[places]" value="<?php echo (int) ( $d['places'] ?? 0 ) ?: ''; ?>"></p>
			<p><button type="submit" class="mm-button">Créer la partie</button></p>
		</form>
		<?php endif; ?>
		<?php Router::bouton( 'import_ignorer', $iid, 'Ignorer cette annonce', array(), 'mm-button-small mm-button-light' ); ?>
	</article>
<?php endforeach; ?>
<?php if ( $pagination ) : ?><nav class="mm-pagination" aria-label="Pages d'annonces"><?php echo wp_kses_post( $pagination ); ?></nav><?php endif; ?>
