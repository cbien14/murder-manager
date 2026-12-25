<?php
/**
 * En-tête et onglets d'une partie que j'organise.
 *
 * @var int    $partie_id
 * @var string $onglet
 */

use MurderManager\Files\Documents;
use MurderManager\Mj\Router;
use MurderManager\PostTypes\Partie;
use MurderManager\Recruitment\Repository;

defined( 'ABSPATH' ) || exit;

$compte = array(
	'candidatures' => count( Repository::for_partie( $partie_id, Repository::ACTIFS ) ),
	'documents'    => count( Documents::for_partie( $partie_id ) ),
);
?>
<p><a href="<?php echo esc_url( Router::url() ); ?>">← J'organise</a></p>
<h2><?php echo esc_html( get_the_title( $partie_id ) ); ?></h2>
<p class="mm-badges">
	<?php echo \MurderManager\PostTypes\Scenario::type_badge_html( Partie::scenario_id( $partie_id ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
	<span class="mm-badge mm-statut-<?php echo esc_attr( Partie::statut( $partie_id ) ); ?>"><?php echo esc_html( Partie::statut_label( $partie_id ) ); ?></span>
	<span class="mm-badge"><?php echo (int) Repository::count( $partie_id, Repository::STATUT_RETENU ); ?> / <?php echo (int) Partie::places_max( $partie_id ); ?> places attribuées</span>
	<?php if ( 'publish' === get_post_status( $partie_id ) ) : ?><a href="<?php echo esc_url( get_permalink( $partie_id ) ); ?>">Voir la page publique</a><?php endif; ?>
</p>
<nav class="mm-tabs" aria-label="Gérer la partie">
	<?php foreach ( Router::ONGLETS as $cle => $label ) : ?>
		<a href="<?php echo esc_url( Router::partie_url( $partie_id, $cle ) ); ?>" class="<?php echo $cle === $onglet ? 'is-active' : ''; ?>"<?php echo $cle === $onglet ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label . ( empty( $compte[ $cle ] ) ? '' : ' (' . $compte[ $cle ] . ')' ) ); ?></a>
	<?php endforeach; ?>
</nav>
