<?php
/**
 * All in One SEO 4, as far as the SEO Connector uses it: aioseo() and its model
 * AIOSEO\Plugin\Common\Models\Post (getPost() loads the whole row, save() writes every column
 * back, as AIOSEO's Model::save() does). Required by run.php only for its All in One SEO checks.
 */

namespace AIOSEO\Plugin\Common\Models {

	class Post {
		public $post_id;
		public $title;
		public $description;
		public $keyphrases;
		public $robots_default = true;
		public $robots_noindex = false;
		public $canonical_url;
		public $og_title;

		public static function getPost( $postId ) {
			$p          = new self();
			$p->post_id = (int) $postId;
			if ( isset( $GLOBALS['__aioseo'][ (int) $postId ] ) ) {
				foreach ( $GLOBALS['__aioseo'][ (int) $postId ] as $k => $v ) {
					$p->$k = 'keyphrases' === $k && is_string( $v ) ? json_decode( $v ) : $v;
				}
			}

			return $p;
		}

		public function save() {
			$row = get_object_vars( $this );
			if ( is_object( $row['keyphrases'] ) || is_array( $row['keyphrases'] ) ) {
				$row['keyphrases'] = json_encode( $row['keyphrases'] );
			}
			$GLOBALS['__aioseo'][ (int) $this->post_id ] = $row;
			$GLOBALS['__aioseo_saves']                   = isset( $GLOBALS['__aioseo_saves'] ) ? $GLOBALS['__aioseo_saves'] + 1 : 1;
		}
	}
}

namespace {

	function aioseo() {
		return (object) array( 'meta' => (object) array() );
	}
}
