<?php
/**
 * Fiches et documents de la partie.
 *
 * @var int      $partie_id
 * @var string   $onglet
 * @var object[] $docs
 * @var int[]    $persos
 * @var object[] $retenus
 * @var object[] $a_reprendre documents du scénario pas encore dans la partie
 */

use MurderManager\Files\Documents;
use MurderManager\Front\Templates;
use MurderManager\Mj\Router;
use MurderManager\PostTypes\Partie;
use MurderManager\Recruitment\Repository;
use MurderManager\Settings;
use MurderManager\Util;

defined( 'ABSPATH' ) || exit;

$joue_par = array();
foreach ( $retenus as $c ) {
	if ( $c->personnage_id ) {
		$joue_par[ (int) $c->personnage_id ] = Repository::display_name( $c );
	}
}
$avec_fiche = array_map( static fn( $d ) => (int) $d->personnage_id, $docs );
$manquantes = array_diff( array_keys( $joue_par ), $avec_fiche );
$a_envoyer  = count( array_filter( $docs, static fn( $d ) => ! $d->distribue_le && ! Documents::pour_mj( $d ) ) );
echo Templates::render( 'mj/entete', compact( 'partie_id', 'onglet' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
?>
<?php if ( ! Partie::casting_publie( $partie_id ) ) : ?>
	<p class="mm-notice">Tu peux préparer les fiches dès maintenant. Les fiches personnage ne seront visibles par les joueureuses qu'après la publication du casting.</p>
<?php endif; ?>
<?php if ( $a_reprendre ) : ?>
	<div class="mm-notice">
		<p>Le scénario a <?php echo count( $a_reprendre ); ?> document(s) que cette partie n'a pas encore : <?php echo esc_html( implode( ', ', wp_list_pluck( $a_reprendre, 'titre' ) ) ); ?>.</p>
		<?php Router::bouton( 'doc_reprendre', $partie_id, 'Reprendre les documents du scénario', array(), 'mm-button-small' ); ?>
	</div>
<?php endif; ?>
<?php if ( $manquantes ) : ?>
	<p class="mm-notice">Fiche manquante pour : <?php echo esc_html( implode( ', ', array_map( 'get_the_title', $manquantes ) ) ); ?></p>
<?php endif; ?>

<?php if ( ! $docs ) : ?>
	<p class="mm-muted">Aucun document pour l'instant.</p>
<?php else : ?>
	<table class="mm-table mm-empilable">
		<thead><tr><th>Document</th><th>Pour</th><th>Disponibilité</th><th>Téléchargé par</th><th></th></tr></thead>
		<tbody>
		<?php foreach ( $docs as $d ) : ?>
			<?php $pid = (int) $d->personnage_id; ?>
			<tr>
				<td data-label="Document"><a href="<?php echo esc_url( Documents::url( (int) $d->id ) ); ?>"><strong><?php echo esc_html( $d->titre ); ?></strong></a><br><small class="mm-muted"><?php echo esc_html( ( Documents::TYPES[ $d->type ] ?? $d->type ) . ' · ' . size_format( (int) $d->taille ) . ( $d->source_id ? ' · copié du scénario' : '' ) ); ?></small></td>
				<td data-label="Pour"><?php echo esc_html( $pid ? get_the_title( $pid ) . ( isset( $joue_par[ $pid ] ) ? ' → ' . $joue_par[ $pid ] : ' (non attribué)' ) : Documents::destinataire( $d ) ); ?></td>
				<td data-label="Disponibilité">
					<?php
					if ( Documents::pour_mj( $d ) ) {
						echo '<em>Jamais distribué</em>';
					} elseif ( ! $d->distribue_le ) {
						echo '<em>Pas encore distribué</em>';
					} else {
						echo esc_html( Documents::is_available( $d ) ? 'Distribué le ' . Util::format_datetime( $d->distribue_le, 'j M Y' ) : 'Visible le ' . Util::format_datetime( $d->visible_a_partir, 'j M Y H:i' ) );
					}
					?>
				</td>
				<td data-label="Téléchargé par"><?php echo esc_html( implode( ', ', array_map( array( Util::class, 'user_name' ), Documents::downloaders( (int) $d->id ) ) ) ?: '—' ); ?></td>
				<td><?php Router::bouton( 'doc_supprimer', $partie_id, 'Supprimer', array( 'doc' => $d->id ), 'mm-button-small mm-button-secondary', 'Supprimer ce document ?' ); ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
<?php endif; ?>

<?php
if ( $a_envoyer ) {
	Router::bouton( 'doc_distribuer', $partie_id, sprintf( 'Distribuer %d document(s) aux joueureuses', $a_envoyer ), array(), '', 'Distribuer les documents ?' . \MurderManager\Emails::si_actif( 'documents', ' Chaque joueureuse retenu·e recevra un e-mail.' ) );
}
?>

<section class="mm-section">
	<h3>Ajouter un document</h3>
	<?php Router::form( 'doc_ajouter', $partie_id ); ?>
		<p>
			<label for="mm-doc-type">Type</label>
			<select name="type" id="mm-doc-type">
				<?php foreach ( Documents::TYPES as $k => $label ) : ?><option value="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $label ); ?></option><?php endforeach; ?>
			</select>
		</p>
		<p>
			<label for="mm-doc-perso">Personnage (pour une fiche personnage)</label>
			<select name="personnage" id="mm-doc-perso">
				<option value="0">—</option>
				<?php foreach ( $persos as $pid ) : ?><option value="<?php echo (int) $pid; ?>"><?php echo esc_html( get_the_title( $pid ) . ( isset( $joue_par[ $pid ] ) ? ' → ' . $joue_par[ $pid ] : '' ) ); ?></option><?php endforeach; ?>
			</select>
		</p>
		<p><label for="mm-doc-titre">Titre</label><input type="text" name="titre" id="mm-doc-titre" maxlength="200"><span class="mm-help">Vide = nom du fichier.</span></p>
		<p><label for="mm-doc-visible">Visible à partir du (facultatif)</label><input type="datetime-local" name="visible" id="mm-doc-visible"></p>
		<p>
			<label for="mm-doc-file">Fichier</label>
			<input type="file" name="fichier" id="mm-doc-file" required accept=".pdf,.doc,.docx,.odt,.txt,.md,.jpg,.jpeg,.png,.webp,.mp3,.zip">
			<span class="mm-help"><?php echo esc_html( size_format( min( wp_max_upload_size(), max( 1, (int) Settings::get( 'doc_max_mo' ) ) * MB_IN_BYTES ) ) ); ?> maximum.</span>
		</p>
		<p><button type="submit" class="mm-button">Ajouter</button></p>
	</form>
</section>
