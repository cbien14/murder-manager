<?php
namespace MurderManager;

defined( 'ABSPATH' ) || exit;

/**
 * Statut adhérent, lu côté WordPress : rôle configurable et/ou meta utilisateur.
 * Le filtre mm_is_adherent permet de brancher une autre source (HelloAsso, Discord...).
 */
final class Membership {

	public static function is_adherent( int $user_id ): bool {
		$result = false;
		$user   = $user_id ? get_userdata( $user_id ) : false;

		if ( $user ) {
			$role = (string) Settings::get( 'adherent_role' );
			if ( $role && in_array( $role, (array) $user->roles, true ) ) {
				$result = true;
			}
			$meta_key = (string) Settings::get( 'adherent_meta_key' );
			if ( ! $result && $meta_key ) {
				$expected = (string) Settings::get( 'adherent_meta_value' );
				$value    = (string) get_user_meta( $user_id, $meta_key, true );
				$result   = '' === $expected ? '' !== $value : $value === $expected;
			}
			if ( ! $result && user_can( $user, 'mm_manage_all' ) ) {
				$result = true;
			}
		}

		/**
		 * Filtre le statut adhérent d'un utilisateur.
		 *
		 * @param bool $result
		 * @param int  $user_id
		 */
		return (bool) apply_filters( 'mm_is_adherent', $result, $user_id );
	}
}
