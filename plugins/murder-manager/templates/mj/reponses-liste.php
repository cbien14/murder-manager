<?php
/**
 * Réponses d'un·e joueureuse au questionnaire, une question sous l'autre.
 *
 * @var array  $schema
 * @var array  $rep    réponses (id de question => valeur)
 * @var object $c      candidature
 * @var bool   $voeux  afficher aussi la question des vœux de personnages
 */

use MurderManager\Forms\Validator;

defined( 'ABSPATH' ) || exit;

$champs = array_filter( $schema, static fn( $f ) => $voeux || 'voeux' !== $f['type'] );
if ( ! $rep && ! $c->commentaire ) {
	return;
}
?>
<dl class="mm-reponses-liste">
	<?php foreach ( $champs as $f ) : ?>
		<dt><?php echo esc_html( $f['label'] ); ?></dt>
		<dd><?php echo Validator::format_html( $f, $rep[ $f['id'] ] ?? null ); // phpcs:ignore WordPress.Security.EscapeOutput ?></dd>
	<?php endforeach; ?>
	<?php if ( $c->commentaire ) : ?>
		<dt>Mot laissé à l'inscription</dt>
		<dd><?php echo nl2br( esc_html( $c->commentaire ) ); ?></dd>
	<?php endif; ?>
</dl>
