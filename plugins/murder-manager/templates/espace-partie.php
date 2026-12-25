<?php
/**
 * Espace joueur : détail d'une partie (personnage, documents, table, réponses).
 * Surchargeable : {theme}/murder-manager/espace-partie.php
 *
 * @var int         $user_id
 * @var int         $partie_id
 * @var object|null $candidature
 * @var bool        $is_mj
 * @var object[]    $table      candidatures retenues (si casting publié)
 * @var object[]    $documents  documents accessibles
 */

use MurderManager\Files\Documents;
use MurderManager\Forms\FormSchema;
use MurderManager\Forms\Validator;
use MurderManager\Front\Pages;
use MurderManager\PostTypes\Partie;
use MurderManager\Recruitment\Repository;
use MurderManager\Recruitment\Service;
use MurderManager\Util;

defined( 'ABSPATH' ) || exit;

$scenario_id = Partie::scenario_id( $partie_id );
$retenue     = Partie::date_retenue( $partie_id );
$retenu      = $candidature && Repository::STATUT_RETENU === $candidature->statut;
$perso       = $retenu && $candidature->personnage_id && Partie::casting_publie( $partie_id ) ? (int) $candidature->personnage_id : 0;
$voir_persos = $is_mj || Partie::distribution_visible( $partie_id );
$mjs         = array_map( array( Util::class, 'user_name' ), Partie::all_mj_ids( $partie_id ) );
?>
<div class="mm mm-espace-partie">
	<?php echo \MurderManager\Front\Templates::flash_html(); // phpcs:ignore WordPress.Security.EscapeOutput ?>
	<p><a href="<?php echo esc_url( Pages::espace_url() ); ?>">← Mon espace</a></p>
	<h2><?php echo esc_html( get_the_title( $partie_id ) ); ?></h2>

	<div class="mm-partie-infos">
		<div class="mm-badges">
			<?php echo \MurderManager\PostTypes\Scenario::type_badge_html( Partie::scenario_id( $partie_id ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			<span class="mm-badge mm-statut-<?php echo esc_attr( Partie::statut( $partie_id ) ); ?>"><?php echo esc_html( Partie::statut_label( $partie_id ) ); ?></span>
			<?php if ( $candidature ) : ?>
				<span class="mm-badge"><?php echo esc_html( Repository::STATUTS[ $candidature->statut ] ); ?></span>
			<?php endif; ?>
		</div>
		<dl class="mm-facts">
			<?php if ( $scenario_id ) : ?><dt>Scénario</dt><dd><?php echo \MurderManager\PostTypes\Scenario::link( $scenario_id ); // phpcs:ignore WordPress.Security.EscapeOutput ?></dd><?php endif; ?>
			<dt>Date</dt><dd><?php echo $retenue ? esc_html( Util::format_datetime( $retenue->debut ) ) : 'à fixer'; ?></dd>
			<?php $lieu = Partie::lieu_pour( $partie_id, get_current_user_id() ); ?>
			<?php if ( $lieu ) : ?><dt>Lieu</dt><dd><?php echo esc_html( $lieu ); ?></dd><?php endif; ?>
			<?php if ( Partie::lieu( $partie_id ) && ! Partie::adresse_visible( $partie_id, get_current_user_id() ) ) : ?><dt>Adresse</dt><dd class="mm-muted">communiquée aux joueureuses retenu·es</dd><?php endif; ?>
			<?php if ( $mjs ) : ?><dt>MJ</dt><dd><?php echo esc_html( Util::human_list( $mjs ) ); ?></dd><?php endif; ?>
		</dl>
		<?php if ( 'publish' === get_post_status( $partie_id ) ) : ?><p><a href="<?php echo esc_url( get_permalink( $partie_id ) ); ?>">Voir l'annonce de la partie</a></p><?php endif; ?>
		<?php if ( $is_mj ) : ?><p><a class="mm-button" href="<?php echo esc_url( \MurderManager\Mj\Router::partie_url( $partie_id ) ); ?>">Gérer la partie</a></p><?php endif; ?>
	</div>

	<?php if ( $perso ) : ?>
		<section class="mm-section">
			<h3>Ton personnage : <?php echo esc_html( get_the_title( $perso ) ); ?></h3>
			<?php if ( has_post_thumbnail( $perso ) ) : ?><?php echo get_the_post_thumbnail( $perso, 'thumbnail' ); ?><?php endif; ?>
			<?php echo wp_kses_post( wpautop( get_post_field( 'post_content', $perso ) ) ); ?>
		</section>
	<?php elseif ( $retenu ) : ?>
		<p class="mm-notice">Tu es retenu·e ! Ton personnage te sera communiqué à la publication du casting.</p>
	<?php endif; ?>

	<?php echo \MurderManager\Front\Templates::render( 'contribution', array( 'candidature' => $candidature ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?>

	<?php if ( $candidature && true === \MurderManager\Forms\Questionnaire::can_fill( $partie_id, $user_id ) ) : ?>
		<section class="mm-section" id="mm-questionnaire">
			<h3>Questionnaire de casting</h3>
			<?php if ( ! \MurderManager\Forms\Questionnaire::is_filled( (int) $candidature->id ) ) : ?>
				<p class="mm-notice"><?php echo $retenu ? 'Tu es retenu·e ! Aide les MJ à te trouver le bon personnage en remplissant ce questionnaire.' : 'Les MJ choisissent les joueureuses aussi d\'après ce questionnaire : remplis-le pour que ta candidature soit complète.'; ?></p>
			<?php else : ?>
				<p class="mm-muted">Tes réponses sont enregistrées. Tu peux les modifier jusqu'à la publication du casting.</p>
			<?php endif; ?>
			<?php \MurderManager\Forms\Renderer::form( $partie_id, $candidature, Pages::espace_url( $partie_id ) ); ?>
		</section>
	<?php endif; ?>

	<section class="mm-section">
		<h3>Documents</h3>
		<?php if ( $documents ) : ?>
			<ul class="mm-docs">
				<?php foreach ( $documents as $d ) : ?>
					<li>
						<span><strong><?php echo esc_html( $d->titre ); ?></strong> <span class="mm-muted">— <?php echo esc_html( Documents::TYPES[ $d->type ] ); ?><?php echo Documents::TYPE_PERSONNAGE === $d->type && $is_mj ? ' (' . esc_html( get_the_title( (int) $d->personnage_id ) ) . ')' : ''; ?></span></span>
						<a class="mm-button" href="<?php echo esc_url( Documents::url( (int) $d->id ) ); ?>">Télécharger</a>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php else : ?>
			<p class="mm-muted">Aucun document disponible pour l'instant.</p>
		<?php endif; ?>
	</section>

	<?php if ( $table ) : ?>
		<section class="mm-section">
			<h3>La partie</h3>
			<table class="mm-table">
				<thead><tr><th>Joueureuse</th><?php if ( $voir_persos ) : ?><th>Personnage</th><th>Présentation</th><?php endif; ?></tr></thead>
				<tbody>
				<?php foreach ( $table as $r ) : ?>
					<tr class="<?php echo (int) $r->user_id === $user_id ? 'mm-moi' : ''; ?>">
						<td><?php echo esc_html( Repository::display_name( $r ) ); ?></td>
						<?php if ( $voir_persos ) : ?>
						<td><?php echo $r->personnage_id ? esc_html( get_the_title( (int) $r->personnage_id ) ) : '—'; ?></td>
						<td class="mm-muted"><?php echo $r->personnage_id ? esc_html( wp_trim_words( wp_strip_all_tags( get_post_field( 'post_content', (int) $r->personnage_id ) ), 18 ) ) : ''; ?></td>
						<?php endif; ?>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</section>
	<?php endif; ?>

	<?php if ( $candidature ) : ?>
		<?php
		$schema  = \MurderManager\Forms\Questionnaire::schema( $partie_id, $candidature );
		$reps    = FormSchema::responses( (int) $candidature->id );
		$dispos  = Repository::dispos( (int) $candidature->id );
		$ouverte = in_array( $candidature->statut, Repository::ACTIFS, true ) && true === Service::can_apply( $partie_id, $user_id );
		?>
		<section class="mm-section">
			<h3>Ma candidature</h3>
			<?php if ( $dispos ) : ?>
				<p><strong>Mes disponibilités :</strong></p>
				<ul>
					<?php foreach ( Partie::dates( $partie_id ) as $d ) : ?>
						<li><?php echo esc_html( Util::format_datetime( $d->debut ) . ' : ' . ( Repository::DISPOS[ $dispos[ (int) $d->id ] ?? '' ] ?? '?' ) ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php if ( $reps && true !== \MurderManager\Forms\Questionnaire::can_fill( $partie_id, $user_id ) ) : ?>
				<p><strong>Mes réponses au questionnaire :</strong></p>
				<dl class="mm-facts">
					<?php foreach ( $schema as $f ) : ?>
						<dt><?php echo esc_html( $f['label'] ); ?></dt>
						<dd><?php echo esc_html( Validator::format( $f, $reps[ $f['id'] ] ?? null ) ); ?></dd>
					<?php endforeach; ?>
				</dl>
			<?php endif; ?>
			<?php $sans_dispos = ! $dispos && Partie::dates( $partie_id ); ?>
			<?php if ( $ouverte && $sans_dispos ) : ?>
				<p class="mm-notice">Tu n'as pas encore donné tes disponibilités.</p>
			<?php endif; ?>
			<?php if ( $ouverte ) : ?>
				<p><a class="mm-button" href="<?php echo esc_url( get_permalink( $partie_id ) . '#mm-candidature' ); ?>"><?php echo $sans_dispos ? 'Donner mes disponibilités' : 'Modifier ma candidature'; ?></a></p>
			<?php endif; ?>
		</section>
	<?php endif; ?>
</div>
