<?php
/**
 * Proposer une partie (partie_id = 0) ou modifier son organisation.
 *
 * @var int    $partie_id
 * @var int    $user_id
 * @var string $onglet
 */

use MurderManager\Admin\PartieMetabox;
use MurderManager\Front\Templates;
use MurderManager\HelloAsso\Billetterie;
use MurderManager\HelloAsso\Contributions;
use MurderManager\Mj\Router;
use MurderManager\Organisation\Parties;
use MurderManager\PostTypes\Partie;
use MurderManager\PostTypes\Scenario;
use MurderManager\Recruitment\Repository;
use MurderManager\Settings;
use MurderManager\Util;

defined( 'ABSPATH' ) || exit;

$statut    = $partie_id ? Partie::statut( $partie_id ) : Partie::STATUT_BROUILLON;
$scenarios = Scenario::utilisables_par( $user_id );
$actuel    = $partie_id ? Partie::scenario_id( $partie_id ) : 0;
if ( $actuel && Scenario::TYPE === get_post_type( $actuel ) && ! in_array( $actuel, wp_list_pluck( $scenarios, 'ID' ), true ) ) {
	$scenarios[] = get_post( $actuel ); // Co-MJ : le scénario de la partie n'est pas à lui.
}
$choisi   = (int) Router::old( 'scenario_id', $actuel );
$dates    = $partie_id ? Partie::dates( $partie_id ) : array();
$retenue  = $partie_id ? (int) get_post_meta( $partie_id, 'date_retenue_id', true ) : 0;
$totals   = $dates ? Repository::dispo_totals( $partie_id ) : array();
$visible  = (string) Router::old( 'persos_visibilite', $partie_id ? Partie::persos_visibilite( $partie_id ) : Partie::PERSOS_MASQUES );
$demandee = $partie_id && get_post_meta( $partie_id, 'validation_demandee', true );
?>
<?php if ( $partie_id ) : ?>
	<?php echo Templates::render( 'mj/entete', compact( 'partie_id', 'onglet' ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?>

	<?php if ( $demandee ) : ?>
		<p class="mm-notice">L'ouverture de l'appel attend l'accord d'un·e admin.<?php echo esc_html( \MurderManager\Emails::si_actif( 'partie_validee', ' Tu seras prévenu·e par e-mail.' ) ); ?></p>
	<?php elseif ( Partie::STATUT_BROUILLON === $statut ) : ?>
		<div class="mm-notice">
			<p>Cette partie est en préparation : personne d'autre que ses MJ ne la voit. Quand tout est prêt, ouvre l'appel à joueureuses.</p>
			<?php
			Router::bouton(
				'partie_ouvrir',
				$partie_id,
				Parties::attend_validation( $partie_id, $user_id ) ? 'Demander l\'ouverture de l\'appel' : 'Ouvrir l\'appel à joueureuses',
				array(),
				'',
				'As-tu enregistré tes dernières modifications ? L\'annonce sera visible par l\'ensemble des membres' . ( Settings::get( 'discord_publish_enabled' ) ? ' et publiée sur Discord.' : '.' )
			);
			?>
		</div>
	<?php endif; ?>
<?php else : ?>
	<p><a href="<?php echo esc_url( Router::url() ); ?>">← J'organise</a></p>
	<h2>Proposer une partie</h2>
	<p><?php echo \MurderManager\Roles::is_admin( $user_id ) ? 'Tu en seras le MJ, sauf si tu choisis un·e autre auteur·ice ci-dessous.' : 'Tu en seras le MJ.'; ?> Elle reste en préparation, invisible des autres, jusqu'à ce que tu ouvres l'appel à joueureuses.</p>
<?php endif; ?>

<?php Router::form( 'partie_save', $partie_id ); ?>
	<fieldset class="mm-fieldset">
		<legend>La partie</legend>
		<?php if ( $scenarios ) : ?>
			<p>
				<label for="mm_scenario_id">Scénario</label>
				<select id="mm_scenario_id" name="mm_data[scenario_id]">
					<option value="0">— Nouveau scénario (titre ci-dessous) —</option>
					<?php foreach ( $scenarios as $s ) : ?>
						<option value="<?php echo (int) $s->ID; ?>" data-max="<?php echo (int) Scenario::get( $s->ID, 'joueurs_max' ); ?>" <?php selected( $choisi, $s->ID ); ?>><?php echo esc_html( get_the_title( $s ) ); ?></option>
					<?php endforeach; ?>
				</select>
				<span class="mm-help">La liste contient tes scénarios, ceux partagés avec toi et ceux que leur auteur·ice a ouverts à tout le monde. Il en manque un ? Demande à son auteur·ice de le partager avec toi.</span>
			</p>
		<?php else : ?>
			<p class="mm-notice">Tu n'as pas encore de scénario : donne un titre ci-dessous pour en créer un. Pour jouer un scénario existant, demande à son auteur·ice de le partager avec toi (dans « Mes scénarios », rubrique « Partage ») ou de l'ouvrir à tout le monde : tu pourras alors le choisir ici dans une liste.</p>
		<?php endif; ?>
		<p>
			<label for="mm_nouveau_scenario"><?php echo $scenarios ? 'Ou titre d\'un nouveau scénario' : 'Titre de ton nouveau scénario'; ?></label>
			<input type="text" id="mm_nouveau_scenario" name="mm_data[nouveau_scenario]" value="<?php echo esc_attr( Router::old( 'nouveau_scenario' ) ); ?>" <?php echo $scenarios ? '' : 'required'; ?>>
			<span class="mm-help">Il est créé tout de suite ; tu ajouteras ses personnages ensuite, dans « Mes scénarios ».</span>
		</p>
		<?php if ( \MurderManager\Roles::is_admin( $user_id ) ) : ?>
			<?php $auteur_actuel = (int) Router::old( 'auteur', $partie_id ? (int) get_post_field( 'post_author', $partie_id ) : $user_id ); ?>
			<p>
				<label for="mm_auteur">Auteur·ice (MJ principal·e)</label>
				<select id="mm_auteur" name="mm_data[auteur]">
					<?php foreach ( get_users( array( 'orderby' => 'display_name', 'fields' => array( 'ID', 'display_name' ) ) ) as $u ) : ?>
						<option value="<?php echo (int) $u->ID; ?>" <?php selected( $auteur_actuel, (int) $u->ID ); ?>><?php echo esc_html( $u->display_name ); ?></option>
					<?php endforeach; ?>
				</select>
				<span class="mm-help">Réservé aux admins : n'importe quel compte du site, adhérent·e ou non. Cette personne gère la partie comme MJ.</span>
			</p>
		<?php endif; ?>
		<p>
			<label for="mm_titre">Titre de la partie</label>
			<input type="text" id="mm_titre" name="mm_data[titre]" value="<?php echo esc_attr( Router::old( 'titre', $partie_id ? get_post_field( 'post_title', $partie_id, 'raw' ) : '' ) ); ?>">
			<span class="mm-help">Laisse vide pour utiliser le scénario et la première date.</span>
		</p>
		<p>
			<label for="mm_annonce">Annonce aux joueureuses</label>
			<textarea id="mm_annonce" name="mm_data[annonce]" rows="8"><?php echo esc_textarea( Router::old( 'annonce', $partie_id ? Util::texte_input( get_post_field( 'post_content', $partie_id, 'raw' ) ) : '' ) ); ?></textarea>
			<span class="mm-help">Ambiance, infos pratiques, costumes… Ce texte est public.</span>
		</p>
		<p>
			<label for="mm_ville">Ville ou quartier</label>
			<input type="text" id="mm_ville" name="mm_data[ville]" value="<?php echo esc_attr( Router::old( 'ville', $partie_id ? Partie::ville( $partie_id ) : '' ) ); ?>" placeholder="Rennes centre">
			<span class="mm-help">Public : affiché sur l'annonce et sur Discord.</span>
		</p>
		<p>
			<label for="mm_lieu">Adresse précise</label>
			<input type="text" id="mm_lieu" name="mm_data[lieu]" value="<?php echo esc_attr( Router::old( 'lieu', $partie_id ? Partie::lieu( $partie_id ) : '' ) ); ?>">
			<span class="mm-help">Visible seulement des MJ et des joueureuses retenu·es (Mon espace, mail de sélection).</span>
		</p>
	</fieldset>

	<fieldset class="mm-fieldset">
		<legend>Dates proposées</legend>
		<p class="mm-muted">Les joueureuses indiquent leurs disponibilités en s'inscrivant. Tu fixes ensuite la date dans l'onglet « Candidatures ».</p>
		<table class="mm-table mm-empilable mm-dates">
			<thead><tr><th>Début</th><th>Fin (facultatif)</th><th>Dispos (oui / peut-être)</th><th></th></tr></thead>
			<tbody id="mm-dates-rows">
				<?php foreach ( $dates as $i => $d ) : ?>
					<?php PartieMetabox::date_row( (string) $i, $d, $totals[ (int) $d->id ] ?? null, (int) $d->id === $retenue ); ?>
				<?php endforeach; ?>
				<?php if ( ! $dates ) : ?>
					<?php PartieMetabox::date_row( '0', null, null, false ); ?>
				<?php endif; ?>
			</tbody>
		</table>
		<template id="mm-date-template"><?php PartieMetabox::date_row( '__i__', null, null, false ); ?></template>
		<p><button type="button" class="mm-button mm-button-light" id="mm-add-date">+ Ajouter une date</button></p>
	</fieldset>

	<fieldset class="mm-fieldset">
		<legend>Joueureuses</legend>
		<p>
			<label for="mm_places_max">Nombre de places</label>
			<input type="number" min="1" max="200" id="mm_places_max" name="mm_data[places_max]" value="<?php echo esc_attr( Router::old( 'places_max', $partie_id ? get_post_meta( $partie_id, 'places_max', true ) : '' ) ); ?>">
			<span class="mm-help">Vide = le maximum prévu par le scénario.</span>
		</p>
		<p>
			<label for="mm_date_limite">Date limite de candidature (facultatif)</label>
			<input type="datetime-local" id="mm_date_limite" name="mm_data[date_limite_candidature]" value="<?php echo esc_attr( Router::old( 'date_limite_candidature', $partie_id ? Util::mysql_to_input( Partie::date_limite( $partie_id ) ) : '' ) ); ?>">
		</p>
		<p class="mm-case"><label><input type="checkbox" name="mm_data[reservee_adherents]" value="1" <?php checked( (bool) Router::old( 'reservee_adherents', $partie_id && Partie::reservee_adherents( $partie_id ) ) ); ?>> Réservée aux adhérent·es</label></p>
	</fieldset>

	<?php if ( $partie_id ) : ?>
		<fieldset class="mm-fieldset">
			<legend>PAF</legend>
			<?php $etat = Billetterie::etat( $partie_id ); ?>
			<?php $prix = Billetterie::prix( $partie_id ); ?>
			<?php if ( 'gratuite' === $etat ) : ?>
				<p>Partie gratuite.</p>
			<?php elseif ( 'a_lier' === $etat ) : ?>
				<p class="mm-muted">Les admins créent la page de paiement HelloAsso de la partie et fixent le PAF (non adhérent·e, adhérent·e, MJ adhérent·e).</p>
			<?php else : ?>
				<p><a href="<?php echo esc_url( Billetterie::url( $partie_id ) ); ?>" target="_blank" rel="noopener">Page de paiement HelloAsso</a></p>
				<?php if ( $prix ) : ?>
					<p>
						<?php foreach ( Billetterie::TARIFS as $tarif => $label ) : ?>
							<?php echo esc_html( $label . ' : ' . Contributions::euros( $prix[ $tarif ] ) ); ?><br>
						<?php endforeach; ?>
					</p>
				<?php endif; ?>
				<p class="mm-muted">À payer <?php echo esc_html( mb_strtolower( Billetterie::MOMENTS[ Billetterie::moment( $partie_id ) ] ) ); ?>. Prix fixés par les admins.</p>
			<?php endif; ?>
		</fieldset>
	<?php endif; ?>

	<fieldset class="mm-fieldset">
		<legend>Ce que voient les joueureuses</legend>
		<p>
			<label for="mm_questionnaire_moment">Questionnaire de casting</label>
			<select id="mm_questionnaire_moment" name="mm_data[questionnaire_moment]">
				<?php $moment = (string) Router::old( 'questionnaire_moment', $partie_id ? Partie::questionnaire_moment( $partie_id ) : Partie::QUESTIONNAIRE_RETENU ); ?>
				<?php foreach ( Partie::QUESTIONNAIRE_MOMENTS as $value => $label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $moment, $value ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<span class="mm-help">Dès la candidature : ses questions obligatoires le sont pour s'inscrire, et tu vois les réponses dans l'onglet Candidatures.</span>
		</p>
		<p>
			<label for="mm_persos_visibilite">Liste des personnages, avant le casting</label>
			<select id="mm_persos_visibilite" name="mm_data[persos_visibilite]">
				<?php foreach ( Partie::PERSOS_VISIBILITES as $value => $label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $visible, $value ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<span class="mm-help">S'ils sont masqués, la question « vœux de personnages » est retirée du questionnaire.</span>
		</p>
		<p class="mm-case"><label><input type="checkbox" name="mm_data[distribution_visible]" value="1" <?php checked( (bool) Router::old( 'distribution_visible', $partie_id && Partie::distribution_visible( $partie_id ) ) ); ?>> Une fois le casting publié, montrer à la table qui joue quel personnage</label></p>
	</fieldset>

	<p><button type="submit" class="mm-button"><?php echo $partie_id ? 'Enregistrer' : 'Créer la partie'; ?></button></p>
</form>

<?php if ( $partie_id ) : ?>
	<section class="mm-section" id="mm-comj">
		<h3>MJ de la partie</h3>
		<?php $auteur = (int) get_post_field( 'post_author', $partie_id ); ?>
		<ul class="mm-docs">
			<?php foreach ( Partie::all_mj_ids( $partie_id ) as $mid ) : ?>
				<li>
					<span><?php echo esc_html( Util::user_name( $mid ) ); ?> <span class="mm-muted"><?php echo $mid === $auteur ? '— propose la partie' : '— co-MJ'; ?></span></span>
					<?php
					if ( $mid !== $auteur ) {
						Router::bouton( 'mj_retirer', $partie_id, 'Retirer', array( 'membre' => $mid ), 'mm-button-small mm-button-light', 'Retirer ce co-MJ ?' );
					}
					?>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php Router::form( 'mj_ajouter', $partie_id ); ?>
			<p>
				<label for="mm_comj">Ajouter un co-MJ</label>
				<input type="text" id="mm_comj" name="membre" required placeholder="Nom exact sur le site, ou adresse e-mail">
				<span class="mm-help">Un·e co-MJ gère la partie comme toi et peut lire le scénario et tous les personnages.</span>
			</p>
			<p class="mm-case"><label><input type="checkbox" name="confirme" value="1"> L'ajouter même si cette personne s'est inscrite (sa candidature sera retirée)</label></p>
			<p><button type="submit" class="mm-button mm-button-light">Ajouter</button></p>
		</form>
	</section>

	<section class="mm-section">
		<h3>Avancement</h3>
		<div class="mm-actions">
			<?php
			$confirmer = array(
				'annuler' => 'Annuler cette partie ? Elle ne sera plus proposée aux joueureuses.',
				'jouee'   => 'Marquer la partie comme jouée ? Elle passera dans l\'historique des joueureuses.',
			);
			foreach ( Parties::transitions( $partie_id ) as $etape => $label ) {
				Router::bouton( 'partie_etape', $partie_id, $label, array( 'etape' => $etape ), 'annuler' === $etape ? 'mm-button-secondary' : 'mm-button-light', $confirmer[ $etape ] ?? '' );
			}
			if ( Parties::supprimable( $partie_id ) ) {
				Router::bouton( 'partie_supprimer', $partie_id, 'Supprimer', array(), 'mm-button-secondary', 'Supprimer cette partie ?' );
			}
			?>
		</div>
	</section>
<?php endif; ?>
