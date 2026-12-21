<?php
/**
 * Billet du joueur pour une partie (Mon espace › détail d'une partie).
 *
 * @var object|null $candidature
 */

use MurderManager\HelloAsso\Billetterie;
use MurderManager\HelloAsso\Contributions;
use MurderManager\Recruitment\Repository;
use MurderManager\Util;

defined( 'ABSPATH' ) || exit;

if ( ! $candidature || ! $candidature->user_id ) {
	return;
}
$pid   = (int) $candidature->partie_id;
$prix  = Contributions::a_payer( $candidature );
$paie  = Contributions::pour( (int) $candidature->id );
$tarif = Billetterie::tarif_joueur( (int) $candidature->user_id );
$url   = Billetterie::url( $pid );
if ( ! $prix && ! $paie ) {
	return;
}
?>
<section class="mm-section" id="mm-contribution">
	<h3>Billet</h3>
	<?php if ( $paie && Contributions::PAYE === $paie->statut ) : ?>
		<p>Tu as pris ton billet (<?php echo esc_html( Contributions::euros( (int) $paie->montant ) ); ?>) le <?php echo esc_html( Util::format_datetime( $paie->paye_le, 'j F Y' ) ); ?>. Merci !</p>
	<?php elseif ( $paie && Contributions::A_REMBOURSER === $paie->statut ) : ?>
		<p>Ton billet de <?php echo esc_html( Contributions::euros( (int) $paie->montant ) ); ?> va t'être remboursé.</p>
	<?php elseif ( $paie && Contributions::REMBOURSE === $paie->statut && ! Contributions::doit_payer( $candidature ) ) : ?>
		<p>Ton billet t'a été remboursé.</p>
	<?php elseif ( Contributions::doit_payer( $candidature ) ) : ?>
		<p>Ton tarif : <strong><?php echo esc_html( Billetterie::TARIFS[ $tarif ] ); ?> — <?php echo esc_html( Contributions::euros( (int) $prix ) ); ?></strong>.</p>
		<?php if ( $url ) : ?>
			<p><a class="mm-button" href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener">Prendre mon billet sur HelloAsso</a></p>
			<p class="mm-help mm-muted">Choisis le tarif « <?php echo esc_html( Billetterie::TARIFS[ $tarif ] ); ?> » et utilise la même adresse e-mail que sur ce site : c'est grâce à elle que ton billet est relié à ta place. Il apparaît ici dans l'heure. HelloAsso te proposera aussi de laisser un pourboire : il est facultatif.</p>
		<?php else : ?>
			<p class="mm-muted">La billetterie n'est pas encore ouverte : le lien apparaîtra ici.</p>
		<?php endif; ?>
	<?php elseif ( Repository::STATUT_RETENU === $candidature->statut && 'casting' === Billetterie::moment( $pid ) ) : ?>
		<p class="mm-muted">Ton billet (tarif <?php echo esc_html( mb_strtolower( Billetterie::TARIFS[ $tarif ] ) ); ?>, <?php echo esc_html( Contributions::euros( (int) $prix ) ); ?>) sera à prendre après la publication du casting.</p>
	<?php endif; ?>
</section>
