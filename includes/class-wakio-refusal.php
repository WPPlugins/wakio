<?php

namespace Wakio;

defined( 'ABSPATH' ) || exit;

class Refusal extends \Exception {

	private $error_code;

	public function __construct( $error_code, $message ) {
		parent::__construct( $message );
		$this->error_code = $error_code;
	}

	public function error_code() {
		return $this->error_code;
	}
}
