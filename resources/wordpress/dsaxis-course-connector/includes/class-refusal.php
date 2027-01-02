<?php
/**
 * A refusal an action answers with: an HTTP status and one of the contract's error codes
 * (not_found, bad_request, not_allowed, conflict).
 *
 * @package DSAxis\Course
 */

namespace DSAxis\Course;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Refusal extends \Exception {

	/** @var int */
	public $status;

	/** @var string */
	public $reason;

	/**
	 * @param int    $status  HTTP status (4xx).
	 * @param string $reason  The error code DS AXIS reads.
	 * @param string $message Plain English, shown in DS AXIS.
	 */
	public function __construct( $status, $reason, $message ) {
		parent::__construct( (string) $message );
		$this->status = (int) $status;
		$this->reason = (string) $reason;
	}
}
