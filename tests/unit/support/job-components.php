<?php
/**
 * The kinds of work of Jobs, as its app.php has them: loaded only where that file is not.
 *
 * @package Zorderz\Tests
 */

function zjob_components(): array {
	return (array) apply_filters( 'zdz_job_components', array( 'other' => 'Other' ) );
}
