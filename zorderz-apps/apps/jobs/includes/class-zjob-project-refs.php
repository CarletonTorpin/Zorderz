<?php
/**
 * ZJOB_Project_Refs — what a Project points at, by namespace: the published lookup other apps use.
 *
 * A Project holds references to the records it is made of (its estimate, invoice, appointment, CRM lead, receipt,
 * survey, conversation, a logged repair), each keyed by (namespace, external id). This is a thin, stable face over the
 * Flow ref map (Zdz_Flow_Refs) so another app never needs to know the Flow schema:
 *
 *   put( $project_id, $ns, $ref_id, $args )  record that the Project owns $ref_id in $ns. True when stored or
 *                                            already there; false when refused (unknown namespace, an empty or '0'
 *                                            id, another Project already owning it). Never throws.
 *   get( $project_id, $ns )                  the Project's first id in $ns (the one recorded first), or ''.
 *   all( $project_id, $ns )                  every id the Project holds in $ns, in the order recorded.
 *   project_for( $ns, $ref_id )              which Project owns $ref_id in $ns, or ''. A bare reference lookup with
 *                                            no notion of a viewer: every caller gates what it then shows.
 *   for_project( $project_id )               every reference the Project holds, grouped by namespace; each row
 *                                            carries ref_id (the external id).
 *   projects_with_invoice( $number )         the Projects that hold an invoice with this number printed on it.
 *
 * Namespaces are the registered Flow systems (Zjob_Project::NAMESPACES — estimate, invoice, appointment, cut, receipt,
 * survey, conversation, lead, job, repair — plus any a connections pack adds through `zdz_work_item_ref_namespaces`).
 * An estimate reference holds the estimate app's own id, never a bare document number: estimate #12 and invoice #12
 * are different records. An invoice reference holds the billing system's id, or 'own' and the id of one that Estimates
 * made, and beside it the number printed on it (put()'s `number`): that is what a supplier's bill or a receipt carries, so
 * project_for( 'invoice', … ) takes either, and answers a number only while one Project alone has it. A Project may hold
 * many ids in one namespace (two estimates; a deposit and a balance invoice); putting another adds it beside the ones it
 * has. One record still belongs to one Project only.
 *
 * Project ids are the Flow work-item ids (strings).
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Project_Refs {

	/** How sure are we that this reference belongs to this Project? (kept on the ref's sync_state) */
	const CONFIDENCE = array( 'confirmed', 'probable', 'suggested' );

	/** The registered entity for a namespace, or '' when the namespace is unknown. */
	public static function entity( string $ns ): string {
		$ns = sanitize_key( $ns );
		if ( '' === $ns ) {
			return '';
		}
		if ( class_exists( 'Zjob_Appointment_Link' ) && is_callable( array( 'Zjob_Appointment_Link', 'entity_for_system' ) ) ) {
			$e = (string) Zjob_Appointment_Link::entity_for_system( $ns );
			if ( '' !== $e ) {
				return $e;
			}
		}
		return class_exists( 'Zjob_Project' ) ? (string) Zjob_Project::entity_for( $ns ) : '';
	}

	public static function put( string $project_id, string $ns, string $ref_id, array $args = array() ): bool {
		$ref_id = trim( $ref_id );
		// '0' is not an identity, and neither is ''.
		if ( '' === $project_id || '' === $ref_id || '0' === $ref_id || ! class_exists( 'Zdz_Flow_Refs' ) ) {
			return false;
		}
		$entity = self::entity( $ns );
		if ( '' === $entity ) {
			error_log( 'Zorderz Jobs: refused an unknown project reference namespace.' );
			return false;
		}
		// A test Project never takes an estimate that is not its account's, nor an ordinary one a test.
		if ( 'estimate' === sanitize_key( $ns ) && class_exists( 'ZJOB_Project_PV_Test' ) && ( ! ZJOB_Project_PV_Test::pair_ok( $project_id, (int) $ref_id ) || ( ! ZJOB_Project_PV_Test::may_be_test( $project_id ) && is_callable( array( 'ZEST_Privacy_View', 'may_be_test' ) ) && ZEST_Privacy_View::may_be_test( array( 'id' => (int) $ref_id ) ) ) ) ) {
			return false;
		}
		$confidence = (string) ( $args['confidence'] ?? 'confirmed' );
		$confidence = in_array( $confidence, self::CONFIDENCE, true ) ? $confidence : 'confirmed';
		$meta = array( 'sync_state' => $confidence );
		if ( array_key_exists( 'number', $args ) ) { // the number printed on it; null takes it off (the document was deleted)
			$meta['external_version'] = null === $args['number'] ? null : mb_substr( trim( (string) $args['number'] ), 0, 191 );
		}
		try {
			return (bool) Zdz_Flow_Refs::put( $project_id, sanitize_key( $ns ), $entity, $ref_id, $meta );
		} catch ( \Throwable $e ) {
			// Another Project owns it, or the id is not a work item: refused, never thrown at the caller.
			return false;
		}
	}

	public static function get( string $project_id, string $ns ): string {
		$entity = self::entity( $ns );
		if ( '' === $project_id || '' === $entity || ! class_exists( 'Zdz_Flow_Refs' ) ) {
			return '';
		}
		foreach ( Zdz_Flow_Refs::for( $project_id, sanitize_key( $ns ), $entity ) as $r ) {
			$id = (string) ( $r['external_id'] ?? '' );
			if ( '' !== $id ) {
				return $id;
			}
		}
		return '';
	}

	/** @return string[] every id the Project holds in $ns, in the order recorded. */
	public static function all( string $project_id, string $ns ): array {
		$entity = self::entity( $ns );
		if ( '' === $project_id || '' === $entity || ! class_exists( 'Zdz_Flow_Refs' ) ) {
			return array();
		}
		$out = array();
		foreach ( Zdz_Flow_Refs::for( $project_id, sanitize_key( $ns ), $entity ) as $r ) {
			$id = (string) ( $r['external_id'] ?? '' );
			if ( '' !== $id && ! in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	public static function project_for( string $ns, string $ref_id ): string {
		$ref_id = trim( $ref_id );
		$entity = self::entity( $ns );
		if ( '' === $ref_id || '' === $entity || ! class_exists( 'Zdz_Flow_Refs' ) ) {
			return '';
		}
		$pid = Zdz_Flow_Refs::get( sanitize_key( $ns ), $entity, $ref_id );
		if ( null === $pid && 'invoice' === sanitize_key( $ns ) ) {
			$with = self::projects_with_invoice( $ref_id );
			$pid  = 1 === count( $with ) ? $with[0] : null; // two Projects with one number: nobody can tell which
		}
		if ( null === $pid ) {
			return '';
		}
		// A ref owned by some other kind of work item is not a Project.
		if ( class_exists( 'Zjob_Project' ) && null === Zjob_Project::get_raw( (string) $pid ) ) {
			return '';
		}
		return (string) $pid;
	}

	/**
	 * The Projects that hold an invoice with this number printed on it, the zeros before it aside: none, one, or several.
	 *
	 * @return string[]
	 */
	public static function projects_with_invoice( string $number ): array {
		global $wpdb;
		$n = ltrim( ZDZ_Doc_Number::plain( ZDZ_Doc_Number::bare( $number ) ), '0' );
		if ( '' === $n || ! isset( $wpdb ) || ! class_exists( 'Zdz_Flow_DB' ) ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT work_item_id, external_version FROM ' . Zdz_Flow_DB::refs() . " WHERE `system` = 'invoice' AND entity = 'document' AND external_version LIKE %s LIMIT 100", '%' . $wpdb->esc_like( $n ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table; the number is a placeholder.
		$out  = array();
		foreach ( (array) $rows as $r ) {
			if ( ZDZ_Doc_Number::same( $r['external_version'], $n ) ) { // the whole number, not the end of another
				$out[ (string) $r['work_item_id'] ] = true;
			}
		}
		return array_map( 'strval', array_keys( $out ) );
	}

	/** @return array<string, array<int, array>> ns => rows (each with ref_id). */
	public static function for_project( string $project_id ): array {
		if ( '' === $project_id || ! class_exists( 'Zdz_Flow_Refs' ) ) {
			return array();
		}
		$out = array();
		foreach ( Zdz_Flow_Refs::for( $project_id ) as $r ) {
			$ns = (string) ( $r['system'] ?? '' );
			if ( '' === $ns ) {
				continue;
			}
			$r['ns']      = $ns;
			$r['ref_id']  = (string) ( $r['external_id'] ?? '' );
			$out[ $ns ][] = $r;
		}
		return $out;
	}
}
