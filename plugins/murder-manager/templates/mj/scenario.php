<?php
/**
 * Un scénario : informations, personnages, questionnaire modèle, partage.
 *
 * @var int  $scenario_id 0 = nouveau
 * @var int  $user_id
 * @var bool $modifiable  false pour un co-MJ, qui ne peut que lire
 */

use MurderManager\Admin\FormBuilder;
use MurderManager\Files\Documents;
use MurderManager\Forms\FormSchema;
use MurderManager\Mj\Router;
use MurderManager\PostTypes\Personnage;
use MurderManager\PostTypes\Scenario;
use MurderManager\Roles;
use MurderManager\Util;

defined( 'ABSPATH' ) || exit;

$post   = $scenario_id ? get_post( $scenario_id ) : null;
$meta   = static fn( string $cle ) => $scenario_id ? (string) ( Scenario::get( $scenario_id, $cle ) ?: '' ) : '';
$persos = $scenario_id ? Scenario::personnages( $scenario_id ) : array();
$modele = $scenario_id ? FormSchema::get( FormSchema::OBJET_SCENARIO, $scenario_id ) : null;
$champs = array(
	'joueurs_min' => array( 'Joueureuses minimum', 'number' ),
	'joueurs_max' => array( 'Joueureuses maximum', 'number' ),
	'duree'       => array( 'Durée (ex. 4 h)', 'text' ),
	'auteur'      => array( 'Auteur·ice ou éditeur·ice du scénario', 'text' ),
);
?>
<p><a href="<?php echo esc_url( Router::url() ); ?>">← J'organise</a></p>
<h2><?php echo $post ? esc_html( get_the_title( $post ) ) : 'Nouveau scénario'; ?></h2>

<?php if ( ! $modifiable ) : ?>
	<p class="mm-notice">Tu peux lire ce scénario parce que tu es MJ d'une partie qui l'utilise. Seules les personnes choisies par son auteur·ice peuvent le modifier.</p>
	<?php echo wp_kses_post( wpautop( $post->post_excerpt ?: $post->post_content ) ); ?>
	<?php echo Scenario::note_intention_html( $scenario_id, 'h3' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
<?php else : ?>
	<?php Router::form( 'scenario_save', $scenario_id ); ?>
		<fieldset class="mm-fieldset">
			<legend>Le scénario</legend>
			<p><label for="mm_s_titre">Titre</label><input type="text" id="mm_s_titre" name="mm_data[titre]" required value="<?php echo esc_attr( Router::old( 'titre', $post->post_title ?? '' ) ); ?>"></p>
			<p>
				<label for="mm_s_resume">Résumé</label>
				<textarea id="mm_s_resume" name="mm_data[resume]" rows="3"><?php echo esc_textarea( Router::old( 'resume', $post->post_excerpt ?? '' ) ); ?></textarea>
				<span class="mm-help">Affiché sur la page des parties : ne dévoile rien de l'intrigue.</span>
			</p>
			<p>
				<label for="mm_s_desc">Présentation complète</label>
				<textarea id="mm_s_desc" name="mm_data[description]" rows="6"><?php echo esc_textarea( Router::old( 'description', Util::texte_input( $post->post_content ?? '' ) ) ); ?></textarea>
				<span class="mm-help">Visible dans le catalogue public si tu l'y affiches. Pas de secret ici non plus.</span>
			</p>
			<p>
				<label for="mm_s_note">Note d'intention</label>
				<textarea id="mm_s_note" name="mm_data[note_intention]" rows="6" maxlength="<?php echo (int) Scenario::TEXTE_MAX; ?>"><?php echo esc_textarea( Router::old( 'note_intention', $meta( 'note_intention' ) ) ); ?></textarea>
				<span class="mm-help">Ta démarche lors de l'écriture : ce que tu as voulu raconter, l'ambiance, ce que tu proposes aux joueureuses… Elle est publique : affichée sur la page du scénario et sur celle de ses parties. Pas de spoiler.</span>
			</p>
			<div class="mm-grid">
				<?php foreach ( $champs as $cle => [ $label, $type ] ) : ?>
					<p><label for="mm_s_<?php echo esc_attr( $cle ); ?>"><?php echo esc_html( $label ); ?></label><input type="<?php echo esc_attr( $type ); ?>" <?php echo 'number' === $type ? 'min="0" max="200"' : ''; ?> id="mm_s_<?php echo esc_attr( $cle ); ?>" name="mm_data[<?php echo esc_attr( $cle ); ?>]" value="<?php echo esc_attr( Router::old( $cle, $meta( $cle ) ) ); ?>"></p>
				<?php endforeach; ?>
				<p>
					<label for="mm_s_type">Type de jeu</label>
					<?php echo Scenario::type_select( $scenario_id, 'mm_s_type', '', (string) Router::old( 'type_jeu', '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					<span class="mm-help">Murder, JDR, GN… Ses parties en héritent.</span>
				</p>
				<?php
				$genres = get_terms( array( 'taxonomy' => Scenario::TAXONOMY, 'hide_empty' => false, 'fields' => 'names' ) );
				$genre  = $scenario_id ? implode( ', ', wp_get_post_terms( $scenario_id, Scenario::TAXONOMY, array( 'fields' => 'names' ) ) ) : '';
				?>
				<p>
					<label for="mm_s_genre">Genre</label>
					<input type="text" id="mm_s_genre" name="mm_data[genre]" list="mm_s_genres" maxlength="200" value="<?php echo esc_attr( Router::old( 'genre', $genre ) ); ?>" placeholder="Policier, Science-fiction…">
					<?php if ( $genres && ! is_wp_error( $genres ) ) : ?>
						<datalist id="mm_s_genres"><?php foreach ( $genres as $g ) : ?><option value="<?php echo esc_attr( $g ); ?>"></option><?php endforeach; ?></datalist>
					<?php endif; ?>
					<span class="mm-help">Écris ce que tu veux ; sépare plusieurs genres par des virgules.</span>
				</p>
				<?php
				$tws = get_terms( array( 'taxonomy' => Scenario::TAXONOMY_TW, 'hide_empty' => false, 'fields' => 'names' ) );
				$tw  = implode( ', ', Scenario::trigger_warnings( $scenario_id ) );
				?>
				<p>
					<label for="mm_s_tw">Trigger warnings</label>
					<input type="text" id="mm_s_tw" name="mm_data[trigger_warnings]" list="mm_s_tws" maxlength="500" value="<?php echo esc_attr( Router::old( 'trigger_warnings', $tw ) ); ?>" placeholder="Violence, mort, enfermement…">
					<?php if ( $tws && ! is_wp_error( $tws ) ) : ?>
						<datalist id="mm_s_tws"><?php foreach ( $tws as $t ) : ?><option value="<?php echo esc_attr( $t ); ?>"></option><?php endforeach; ?></datalist>
					<?php endif; ?>
					<span class="mm-help">Contenus sensibles du scénario, séparés par des virgules. Ils sont affichés sur l'annonce, avant que les joueureuses s'inscrivent.</span>
				</p>
			</div>
			<p>
				<label for="mm_s_image">Image</label>
				<?php echo $post ? get_the_post_thumbnail( $post, 'thumbnail' ) : ''; ?>
				<input type="file" id="mm_s_image" name="image" accept=".jpg,.jpeg,.png,.webp">
			</p>
			<p class="mm-case"><label><input type="checkbox" name="mm_data[catalogue]" value="1" <?php checked( (bool) Router::old( 'catalogue', $post && 'publish' === $post->post_status ) ); ?>> Afficher le scénario dans le catalogue public du site</label>
			<span class="mm-help">Même affiché, ses personnages et son questionnaire restent privés. Son titre et son résumé apparaissent de toute façon sur les parties ouvertes.</span></p>
			<p class="mm-case"><label><input type="checkbox" name="mm_data[ouvert_mj]" value="1" <?php checked( (bool) Router::old( 'ouvert_mj', $post && \MurderManager\PostTypes\Scenario::ouvert( $post->ID ) ) ); ?>> Tout membre peut proposer une partie avec ce scénario</label>
			<span class="mm-help">Les MJ de cette partie verront alors ses personnages et son questionnaire modèle, sans pouvoir les modifier. Les fiches secrètes restent dans les documents de chaque partie. Pour une seule personne, utilise plutôt le partage.</span></p>
		</fieldset>
		<p><button type="submit" class="mm-button"><?php echo $scenario_id ? 'Enregistrer' : 'Créer le scénario'; ?></button></p>
	</form>
<?php endif; ?>

<?php if ( $scenario_id ) : ?>
	<section class="mm-section" id="mm-personnages">
		<h3>Personnages (<?php echo count( $persos ); ?>)</h3>
		<ul class="mm-list">
			<?php foreach ( $persos as $p ) : ?>
				<li class="mm-list-item">
					<div>
						<h3><?php echo esc_html( get_the_title( $p ) ); ?></h3>
						<div class="mm-muted"><?php echo esc_html( Personnage::genre_label( (string) get_post_meta( $p->ID, 'genre', true ) ) ); ?></div>
						<?php echo wp_kses_post( wpautop( $p->post_content ) ); ?>
					</div>
					<?php if ( $modifiable ) : ?>
						<div class="mm-actions">
							<a class="mm-button mm-button-small mm-button-light" href="<?php echo esc_url( Router::personnage_url( $scenario_id, $p->ID ) ); ?>">Modifier</a>
							<?php Router::bouton( 'perso_supprimer', $p->ID, 'Supprimer', array(), 'mm-button-small mm-button-secondary', 'Supprimer ce personnage ?' ); ?>
						</div>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php if ( $modifiable ) : ?>
			<p><a class="mm-button mm-button-light" href="<?php echo esc_url( Router::personnage_url( $scenario_id ) ); ?>">Ajouter un personnage</a></p>
		<?php endif; ?>
	</section>

	<?php $docs_scenario = Documents::for_scenario( $scenario_id ); ?>
	<section class="mm-section" id="mm-docs-scenario">
		<h3>Documents du scénario (<?php echo count( $docs_scenario ); ?>)</h3>
		<p class="mm-muted">Le matériel de jeu : fiches personnage, règles, univers. Ils sont copiés dans chaque nouvelle partie de ce scénario, où les MJ les distribuent aux joueureuses. Les documents MJ (solution, déroulé, notes…) sont copiés aussi, mais ne sont jamais distribués. Personne d'autre que les MJ et les personnes du partage ne les voit ici.</p>
		<?php if ( $docs_scenario ) : ?>
			<table class="mm-table mm-empilable">
				<thead><tr><th>Document</th><th>Pour</th><?php if ( $modifiable ) : ?><th></th><?php endif; ?></tr></thead>
				<tbody>
				<?php foreach ( $docs_scenario as $d ) : ?>
					<tr>
						<td data-label="Document"><a href="<?php echo esc_url( Documents::url( (int) $d->id ) ); ?>"><strong><?php echo esc_html( $d->titre ); ?></strong></a><br><small class="mm-muted"><?php echo esc_html( ( Documents::TYPES[ $d->type ] ?? $d->type ) . ' · ' . size_format( (int) $d->taille ) ); ?></small></td>
						<td data-label="Pour"><?php echo esc_html( Documents::destinataire( $d ) ); ?></td>
						<?php if ( $modifiable ) : ?>
							<td><?php Router::bouton( 'scenario_doc_supprimer', $scenario_id, 'Retirer', array( 'doc' => $d->id ), 'mm-button-small mm-button-secondary', 'Retirer ce document du scénario ? Les copies déjà faites dans les parties restent.' ); ?></td>
						<?php endif; ?>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php else : ?>
			<p class="mm-muted">Aucun document pour l'instant.</p>
		<?php endif; ?>
		<?php if ( $modifiable ) : ?>
			<?php Router::form( 'scenario_doc_ajouter', $scenario_id ); ?>
				<div class="mm-grid">
					<p>
						<label for="mm-sdoc-type">Type</label>
						<select name="type" id="mm-sdoc-type">
							<?php foreach ( Documents::TYPES as $k => $label ) : ?><option value="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $label ); ?></option><?php endforeach; ?>
						</select>
					</p>
					<p>
						<label for="mm-sdoc-perso">Personnage (pour une fiche personnage)</label>
						<select name="personnage" id="mm-sdoc-perso">
							<option value="0">—</option>
							<?php foreach ( $persos as $p ) : ?><option value="<?php echo (int) $p->ID; ?>"><?php echo esc_html( get_the_title( $p ) ); ?></option><?php endforeach; ?>
						</select>
					</p>
					<p><label for="mm-sdoc-titre">Titre</label><input type="text" name="titre" id="mm-sdoc-titre" maxlength="200"><span class="mm-help">Vide = nom du fichier.</span></p>
				</div>
				<p>
					<label for="mm-sdoc-file">Fichier</label>
					<input type="file" name="fichier" id="mm-sdoc-file" required accept=".pdf,.doc,.docx,.odt,.txt,.md,.jpg,.jpeg,.png,.webp,.mp3,.zip">
					<span class="mm-help"><?php echo esc_html( size_format( min( wp_max_upload_size(), max( 1, (int) \MurderManager\Settings::get( 'doc_max_mo' ) ) * MB_IN_BYTES ) ) ); ?> maximum.</span>
				</p>
				<p><button type="submit" class="mm-button mm-button-light">Ajouter au scénario</button></p>
			</form>
		<?php endif; ?>
	</section>

	<?php if ( $modifiable ) : ?>
		<section class="mm-section" id="mm-modele">
			<h3>Questionnaire modèle</h3>
			<p class="mm-muted">Proposé par défaut aux joueureuses de toutes les parties de ce scénario. Les MJ d'une partie peuvent encore l'adapter pour leur partie.</p>
			<?php Router::form( 'form_scenario', $scenario_id ); ?>
				<p class="mm-case"><label><input type="radio" name="mm_form_mode" value="custom" <?php checked( null !== $modele ); ?>> Un questionnaire propre à ce scénario, modifiable ci-dessous</label></p>
				<p class="mm-case"><label><input type="radio" name="mm_form_mode" value="inherit" <?php checked( null === $modele ); ?>> Utiliser le questionnaire du site</label>
				<span class="mm-help">Le questionnaire commun à l'association, tenu à jour par les admins. Modifier une question ci-dessous repasse sur un questionnaire propre à ce scénario.</span></p>
				<?php if ( array() === $modele ) : ?>
					<p class="mm-notice">Ce questionnaire n'a encore aucune question : ajoute les tiennes ci-dessous, ou choisis « Utiliser le questionnaire du site » et enregistre.</p>
				<?php endif; ?>
				<?php FormBuilder::builder( $modele ?? FormSchema::site_schema() ); ?>
				<p><button type="submit" class="mm-button mm-button-light">Enregistrer le questionnaire</button></p>
			</form>
		</section>
	<?php elseif ( $modele ) : ?>
		<section class="mm-section">
			<h3>Questionnaire modèle</h3>
			<ul><?php foreach ( $modele as $f ) : ?><li><?php echo esc_html( $f['label'] ); ?></li><?php endforeach; ?></ul>
		</section>
	<?php endif; ?>

	<?php if ( Roles::owns_scenario( $user_id, $scenario_id ) ) : ?>
		<section class="mm-section" id="mm-partage">
			<h3>Partage</h3>
			<p class="mm-muted">Les personnes ajoutées ici peuvent modifier le scénario et l'utiliser dans leurs propres parties. Les co-MJ d'une partie peuvent déjà le lire.</p>
			<ul class="mm-docs">
				<?php foreach ( Scenario::partage_ids( $scenario_id ) as $mid ) : ?>
					<li><span><?php echo esc_html( Util::user_name( $mid ) ); ?></span><?php Router::bouton( 'scenario_departager', $scenario_id, 'Retirer', array( 'membre' => $mid ), 'mm-button-small mm-button-light' ); ?></li>
				<?php endforeach; ?>
			</ul>
			<?php Router::form( 'scenario_partager', $scenario_id ); ?>
				<p><label for="mm_s_membre">Partager avec</label><input type="text" id="mm_s_membre" name="membre" required placeholder="Nom exact sur le site, ou adresse e-mail"></p>
				<p><button type="submit" class="mm-button mm-button-light">Partager</button></p>
			</form>
		</section>
		<?php if ( ! Scenario::parties( $scenario_id ) ) : ?>
			<?php Router::bouton( 'scenario_supprimer', $scenario_id, 'Supprimer ce scénario', array(), 'mm-button-secondary', 'Supprimer ce scénario et ses personnages ?' ); ?>
		<?php endif; ?>
	<?php endif; ?>
<?php endif; ?>
