<?php
/**
 * Where to verify a host whose root another site of the multisite network
 * answers (Sitelemetry_Audit_Verification::root_answered_by_other_site()): the
 * "Verify this site" panel and the results call to action of such a site.
 *
 * Expects $sitelemetry_audit_shared (array with host, root_url and root_plugin)
 * from admin/views/settings.php or admin/views/results.php.
 *
 * @package Sitelemetry_Audit
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<p>
	<?php
	printf(
		/* translators: 1: host name of this site, 2: address of the site of the network at the root of that host. */
		esc_html__( 'Sitelemetry fetches the verification file from the root of %1$s, which on this network is answered by another site: %2$s. This site cannot publish the file there.', 'sitelemetry-audit' ),
		'<code>' . esc_html( $sitelemetry_audit_shared['host'] ) . '</code>',
		'<code>' . esc_html( $sitelemetry_audit_shared['root_url'] ) . '</code>'
	);
	?>
</p>
<p>
	<?php if ( $sitelemetry_audit_shared['root_plugin'] ) : ?>
		<?php
		printf(
			/* translators: %s: host name of this site. */
			esc_html__( 'To verify %s with the file, a network administrator verifies it in Settings > Sitelemetry of that site, using an API key of the same Sitelemetry account as this site.', 'sitelemetry-audit' ),
			'<code>' . esc_html( $sitelemetry_audit_shared['host'] ) . '</code>'
		);
		?>
	<?php else : ?>
		<?php
		printf(
			/* translators: %s: host name of this site. */
			esc_html__( 'To verify %s with the file, a network administrator activates Sitelemetry Audit on that site and verifies it in Settings > Sitelemetry there, using an API key of the same Sitelemetry account as this site.', 'sitelemetry-audit' ),
			'<code>' . esc_html( $sitelemetry_audit_shared['host'] ) . '</code>'
		);
		?>
	<?php endif; ?>
</p>
