<?php
/**
 * Contribution du joueur à une partie (Mon espace › détail d'une partie).
 *
 * @var object|null $candidature
 */

use MurderManager\HelloAsso\Client;
use MurderManager\HelloAsso\Contributions;
use MurderManager\Recruitment\Repository;
use MurderManager\Util;

defined( 'ABSPATH' ) || exit;

if ( ! $candidature ) {
	return;
}
$pid  = (int) $candidature->partie_id;
$prix = Contributions::montant( $pid );
$paie = Contributions::pour( (int) $candidature->id );
if ( ! $prix && ! $paie ) {
	return;
}
?>
<section class="mm-section" id="mm-contribution">
	<h3>Contribution</h3>
	<?php if ( $paie && Contributions::PAYE === $paie->statut ) : ?>
		<p>Tu as payé ta contribution de <?php echo esc_html( Contributions::euros( (int) $paie->montant ) ); ?> le <?php echo esc_html( Util::format_datetime( $paie->paye_le, 'j F Y' ) ); ?>. Merci !</p>
	<?php elseif ( $paie && Contributions::A_REMBOURSER === $paie->statut ) : ?>
		<p>Ta contribution de <?php echo esc_html( Contributions::euros( (int) $paie->montant ) ); ?> va t'être remboursée.</p>
	<?php elseif ( $paie && Contributions::REMBOURSE === $paie->statut && ! Contributions::doit_payer( $candidature ) ) : ?>
		<p>Ta contribution t'a été remboursée.</p>
	<?php elseif ( Contributions::doit_payer( $candidature ) ) : ?>
		<p>Les MJ demandent une contribution de <strong><?php echo esc_html( Contributions::euros( $prix ) ); ?></strong> pour cette partie.</p>
		<?php if ( $paie && Contributions::EN_COURS === $paie->statut ) : ?>
			<p class="mm-muted">Un paiement est en cours de vérification. S'il n'a pas abouti, tu peux réessayer.</p>
		<?php endif; ?>
		<?php if ( Client::is_configured() ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="mm_payer">
				<input type="hidden" name="candidature" value="<?php echo (int) $candidature->id; ?>">
				<?php wp_nonce_field( 'mm_payer_' . (int) $candidature->id ); ?>
				<button type="submit" class="mm-button">Payer <?php echo esc_html( Contributions::euros( $prix ) ); ?> sur HelloAsso</button>
			</form>
			<p class="mm-help mm-muted">Tu quittes le site le temps du paiement. HelloAsso te proposera aussi de laisser un pourboire : il est facultatif.</p>
		<?php else : ?>
			<p class="mm-muted">Le paiement en ligne n'est pas disponible : vois avec les MJ pour régler en main propre.</p>
		<?php endif; ?>
	<?php elseif ( Repository::STATUT_RETENU === $candidature->statut && 'casting' === Contributions::moment( $pid ) ) : ?>
		<p class="mm-muted">Une contribution de <?php echo esc_html( Contributions::euros( $prix ) ); ?> te sera demandée après la publication du casting.</p>
	<?php endif; ?>
</section>
