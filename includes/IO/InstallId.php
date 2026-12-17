<?php
/**
 * Stable, non-identifying installation identifier for export packages.
 *
 * @package HeadlessTranslations
 */

namespace HLT\IO;

defined( 'ABSPATH' ) || exit;

/**
 * Generates and persists a random origin identifier for this installation.
 *
 * The identifier is a random token, not the site domain or any personal data,
 * so it does not leak where the content came from. It lets an import confirm a
 * package was produced by this same installation (numeric post IDs alone are
 * never enough to match a package from elsewhere).
 */
class InstallId {

	/**
	 * Option that stores the origin identifier.
	 */
	const OPTION = 'hlt_install_id';

	/**
	 * The installation's origin identifier, creating it once if needed.
	 *
	 * @return string
	 */
	public static function get() {
		$id = get_option( self::OPTION, '' );
		if ( is_string( $id ) && '' !== $id ) {
			return $id;
		}
		$id = 'hlt_' . wp_generate_password( 24, false );
		update_option( self::OPTION, $id, true );
		return $id;
	}

	/**
	 * Whether a package origin matches this installation.
	 *
	 * @param string $origin Origin from a package.
	 * @return bool
	 */
	public static function matches( $origin ) {
		return '' !== (string) $origin && hash_equals( self::get(), (string) $origin );
	}
}
