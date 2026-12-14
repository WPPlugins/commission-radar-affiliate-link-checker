<?php
/**
 * Amazon Creators API client, written to the documented contract (docs/launch/amazon-creators-api-check.md).
 * Fields marked unconfirmed there (result key, no-offer shape) are read defensively; map_item() is the
 * single mapping point.
 *
 * @package CommissionRadar
 */

defined( 'ABSPATH' ) || exit;

/**
 * Token + GetItems client. Errors are returned as codes only; secrets and tokens are never logged or returned.
 */
class ALCHECK_Creators_Client {

	const TOKEN_TRANSIENT_PREFIX = 'alcheck_creators_token_';

	const LIVE = array( 'IN_STOCK', 'IN_STOCK_SCARCE', 'LEADTIME', 'AVAILABLE_DATE', 'PREORDER' );

	/** 401 reasons that a new token cannot fix. */
	const BAD_CREDENTIAL_REASONS = array( 'InvalidIssuer', 'InvalidClient', 'MissingCredential', 'UnsupportedClient' );

	const UNAVAILABLE = array( 'OUT_OF_STOCK', 'UNAVAILABLE' );

	/**
	 * @var array
	 */
	private $creds;

	/**
	 * @var string
	 */
	private $token_url;

	/**
	 * @var string
	 */
	private $api_base;

	/**
	 * @var string
	 */
	private $region;

	/**
	 * @param array  $creds     credential_id, credential_secret.
	 * @param string $token_url Token endpoint of the region.
	 * @param string $api_base  API base URL.
	 * @param string $region    Region (na, eu, fe); keys the token cache.
	 */
	public function __construct( array $creds, $token_url, $api_base, $region = 'na' ) {
		$this->creds     = $creds;
		$this->token_url = (string) $token_url;
		$this->api_base  = rtrim( (string) $api_base, '/' );
		$this->region    = sanitize_key( (string) $region );
	}

	/**
	 * @return string Transient key of this region's token.
	 */
	private function transient_key() {
		return self::TOKEN_TRANSIENT_PREFIX . $this->region;
	}

	/**
	 * Fetch statuses for up to 10 ASINs of one marketplace.
	 *
	 * @param string   $marketplace Marketplace host, e.g. www.amazon.com.
	 * @param string[] $asins       ASINs.
	 * @param string   $partner_tag Tracking ID for this marketplace.
	 * @return array array( ok => true, items => ASIN => array( status, reason ) ) or array( ok => false, error => code ),
	 *               where code is network, http_401, http_429 (plus retry_after seconds), http_4xx, http_5xx,
	 *               bad_credentials, not_eligible or bad_tag.
	 */
	public function get_items( $marketplace, array $asins, $partner_tag ) {
		$asins = array_values( $asins );
		$token = $this->token( false );
		if ( ! $token['ok'] ) {
			return $token;
		}
		$res = $this->post_items( $marketplace, $asins, $partner_tag, $token['token'] );
		if ( ! $res['ok'] && 'http_401' === $res['error'] ) {
			delete_transient( $this->transient_key() );
			$token = $this->token( true );
			if ( ! $token['ok'] ) {
				return $token;
			}
			$res = $this->post_items( $marketplace, $asins, $partner_tag, $token['token'] );
		}
		if ( ! $res['ok'] && 'not_found_all' === $res['error'] ) {
			// Every ASIN in the batch is unknown or not accessible (HTTP 404 ResourceNotFoundException).
			$out = array();
			foreach ( $asins as $asin ) {
				$out[ $asin ] = array( 'status' => 'dead', 'reason' => 'amazon_item_not_accessible' );
			}
			return array( 'ok' => true, 'items' => $out );
		}
		if ( ! $res['ok'] ) {
			return $res;
		}

		$data   = $res['data'];
		$by_id  = array();
		$items  = array();
		foreach ( array( 'itemsResult', 'itemResults' ) as $key ) {
			if ( isset( $data[ $key ]['items'] ) && is_array( $data[ $key ]['items'] ) ) {
				$items = $data[ $key ]['items'];
				break;
			}
		}
		$errors = isset( $data['errors'] ) && is_array( $data['errors'] ) ? $data['errors'] : array();

		foreach ( $items as $item ) {
			if ( is_array( $item ) && isset( $item['asin'] ) && in_array( $item['asin'], $asins, true ) ) {
				$by_id[ $item['asin'] ] = $this->map_item( $item );
			}
		}
		foreach ( $errors as $error ) {
			if ( ! is_array( $error ) ) {
				continue;
			}
			foreach ( $asins as $asin ) {
				if ( isset( $by_id[ $asin ] ) ) {
					continue;
				}
				$id  = isset( $error['itemId'] ) ? (string) $error['itemId'] : '';
				$msg = isset( $error['message'] ) ? (string) $error['message'] : '';
				if ( $id === $asin || ( '' === $id && false !== strpos( $msg, $asin ) ) ) {
					$by_id[ $asin ] = $this->map_item( $error );
				}
			}
		}
		$out = array();
		foreach ( $asins as $asin ) {
			$out[ $asin ] = isset( $by_id[ $asin ] ) ? $by_id[ $asin ] : array( 'status' => 'unknown', 'reason' => 'api_error' );
		}
		return array( 'ok' => true, 'items' => $out );
	}

	/**
	 * The single mapping point. Takes a GetItems item or an `errors` entry.
	 *
	 * @param array $item Item or error entry.
	 * @return array array( status, reason ).
	 */
	public function map_item( array $item ) {
		if ( isset( $item['code'] ) ) {
			if ( 'ItemNotAccessible' === $item['code'] ) {
				return array( 'status' => 'dead', 'reason' => 'amazon_item_not_accessible' );
			}
			return array( 'status' => 'unknown', 'reason' => 'api_error' );
		}
		$listings = isset( $item['offersV2']['listings'] ) && is_array( $item['offersV2']['listings'] ) ? $item['offersV2']['listings'] : array();
		if ( ! $listings ) {
			return array( 'status' => 'unavailable', 'reason' => 'amazon_out_of_stock' );
		}
		$types = array();
		foreach ( $listings as $l ) {
			if ( isset( $l['availability']['type'] ) ) {
				$types[] = (string) $l['availability']['type'];
			}
		}
		if ( array_intersect( $types, self::LIVE ) ) {
			return array( 'status' => 'live', 'reason' => 'amazon_available' );
		}
		if ( array_intersect( $types, self::UNAVAILABLE ) ) {
			return array( 'status' => 'unavailable', 'reason' => 'amazon_out_of_stock' );
		}
		return array( 'status' => 'unknown', 'reason' => 'amazon_availability_unknown' );
	}

	/**
	 * @param string   $marketplace Marketplace.
	 * @param string[] $asins       ASINs.
	 * @param string   $partner_tag Tracking ID.
	 * @param string   $token       Bearer token.
	 * @return array
	 */
	private function post_items( $marketplace, array $asins, $partner_tag, $token ) {
		$response = wp_remote_post(
			$this->api_base . '/catalog/v1/getItems',
			array(
				'timeout'     => 15,
				'redirection' => 0,
				'headers'     => array(
					'Authorization' => 'Bearer ' . $token,
					'x-marketplace' => $marketplace,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'itemIds'     => $asins,
						'itemIdType'  => 'ASIN',
						'marketplace' => $marketplace,
						'partnerTag'  => (string) $partner_tag,
						'resources'   => array( 'offersV2.listings.availability' ),
					)
				),
			)
		);
		$error = $this->error_result( $response, false );
		if ( null !== $error ) {
			return $error;
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			return array( 'ok' => false, 'error' => 'http_5xx' );
		}
		return array( 'ok' => true, 'data' => $data );
	}

	/**
	 * Cached bearer token, or a fresh one.
	 *
	 * @param bool $force Skip the cache.
	 * @return array array( ok, token ) or array( ok => false, error ).
	 */
	private function token( $force ) {
		if ( ! $force ) {
			$cached = get_transient( $this->transient_key() );
			if ( is_string( $cached ) && '' !== $cached ) {
				return array( 'ok' => true, 'token' => $cached );
			}
		}
		$response = wp_remote_post(
			$this->token_url,
			array(
				'timeout'     => 15,
				'redirection' => 0,
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => wp_json_encode(
					array(
						'grant_type'    => 'client_credentials',
						'client_id'     => isset( $this->creds['credential_id'] ) ? $this->creds['credential_id'] : '',
						'client_secret' => isset( $this->creds['credential_secret'] ) ? $this->creds['credential_secret'] : '',
						'scope'         => 'creatorsapi::default',
					)
				),
			)
		);
		$error = $this->error_result( $response, true );
		if ( null !== $error ) {
			return $error;
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || empty( $data['access_token'] ) || ! is_string( $data['access_token'] ) ) {
			return array( 'ok' => false, 'error' => 'http_401' );
		}
		$ttl = isset( $data['expires_in'] ) ? (int) $data['expires_in'] - 60 : 0;
		if ( $ttl > 0 ) {
			set_transient( $this->transient_key(), $data['access_token'], $ttl );
		}
		return array( 'ok' => true, 'token' => $data['access_token'] );
	}

	/**
	 * Turn a failed HTTP response into an error result. Only codes are returned: bodies, tokens and
	 * credentials are never copied out.
	 *
	 * @param array|WP_Error $response    HTTP response.
	 * @param bool           $from_token  True for the token endpoint.
	 * @return array|null array( ok => false, error => code[, retry_after] ), or null for 2xx.
	 */
	private function error_result( $response, $from_token ) {
		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'error' => 'network' );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status >= 200 && $status < 300 ) {
			return null;
		}
		$body   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$body   = is_array( $body ) ? $body : array();
		$type   = isset( $body['type'] ) && is_string( $body['type'] ) ? $body['type'] : '';
		$reason = isset( $body['reason'] ) && is_string( $body['reason'] ) ? $body['reason'] : '';

		if ( 429 === $status ) {
			$retry = 0;
			if ( isset( $body['retryAfterSeconds'] ) && is_numeric( $body['retryAfterSeconds'] ) ) {
				$retry = (int) $body['retryAfterSeconds'];
			} else {
				$header = wp_remote_retrieve_header( $response, 'retry-after' );
				$retry  = is_scalar( $header ) && is_numeric( $header ) ? (int) $header : 0;
			}
			$out = array( 'ok' => false, 'error' => 'http_429' );
			if ( $retry > 0 ) {
				$out['retry_after'] = $retry;
			}
			return $out;
		}
		if ( $from_token && ( 400 === $status || 401 === $status ) ) {
			return array( 'ok' => false, 'error' => 'bad_credentials' );
		}
		if ( 401 === $status ) {
			return array( 'ok' => false, 'error' => in_array( $reason, self::BAD_CREDENTIAL_REASONS, true ) ? 'bad_credentials' : 'http_401' );
		}
		if ( 403 === $status && 'AssociateNotEligible' === $reason ) {
			return array( 'ok' => false, 'error' => 'not_eligible' );
		}
		if ( 400 === $status && in_array( $reason, array( 'InvalidPartnerTag', 'InvalidAssociate' ), true ) ) {
			return array( 'ok' => false, 'error' => 'bad_tag' );
		}
		if ( 404 === $status && 'ResourceNotFoundException' === $type && ! $from_token ) {
			return array( 'ok' => false, 'error' => 'not_found_all' );
		}
		return array( 'ok' => false, 'error' => $status >= 500 ? 'http_5xx' : 'http_4xx' );
	}
}
