<?php
/**
 * Discount fields an add-on registers.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Discounts\Fields;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

/**
 * Validates the fields from `releasecart_discount_fields` and cleans their values.
 *
 * Core registers none. Invalid fields are dropped and the first id wins.
 *
 * @since 1.1.0
 */
final class DiscountFieldRegistry {

	/**
	 * The field types the editor can render.
	 *
	 * @var array<int, string>
	 */
	private const TYPES = array( 'select' );

	/**
	 * Every valid field definition, keyed by id.
	 *
	 * @since 1.1.0
	 *
	 * @return array<string, array<string, mixed>> Fields with id, type, label, options, default and an optional help.
	 */
	public function fields(): array {
		/**
		 * Filters the discount field definitions.
		 *
		 * Each field needs `id`, `type` (`select`), `label`, `options` (at least two
		 * `{ value, label }` rows with string values) and a `default` among the values.
		 * `help` is optional. Values are saved in the discount's settings.
		 *
		 * @since 1.1.0
		 *
		 * @param array<int, array<string, mixed>> $fields The field definitions.
		 */
		$fields = apply_filters( 'releasecart_discount_fields', array() );

		$byId = array();
		foreach ( is_array( $fields ) ? $fields : array() as $field ) {
			$clean = $this->validate( $field );

			if ( null !== $clean && ! isset( $byId[ $clean['id'] ] ) ) {
				$byId[ $clean['id'] ] = $clean;
			}
		}

		return $byId;
	}

	/**
	 * Keep registered ids whose value is one of the field's options.
	 *
	 * @since 1.1.0
	 *
	 * @param array<string, mixed> $settings The raw values, keyed by field id.
	 * @return array<string, string> The clean values.
	 */
	public function sanitize( array $settings ): array {
		$clean = array();

		foreach ( $this->fields() as $id => $field ) {
			$value = $settings[ $id ] ?? null;

			if ( is_string( $value ) && in_array( $value, array_column( $field['options'], 'value' ), true ) ) {
				$clean[ $id ] = $value;
			}
		}

		return $clean;
	}

	/**
	 * Field rows for the admin screen.
	 *
	 * @since 1.1.0
	 *
	 * @return array<int, array<string, mixed>> The rows, in registration order.
	 */
	public function forClient(): array {
		return array_values( $this->fields() );
	}

	/**
	 * Check one definition and keep only the keys the editor reads.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $field The raw definition.
	 * @return array<string, mixed>|null The clean definition, or null when it is invalid.
	 */
	private function validate( $field ): ?array {
		if ( ! is_array( $field ) ) {
			return null;
		}

		$id    = $field['id'] ?? null;
		$label = $field['label'] ?? null;

		// A numeric id would become an integer array key.
		if ( ! is_string( $id ) || '' === $id || is_numeric( $id ) ) {
			return null;
		}

		if ( ! in_array( $field['type'] ?? null, self::TYPES, true ) || ! is_string( $label ) || '' === $label ) {
			return null;
		}

		$options = $this->options( $field['options'] ?? null );

		if ( count( $options ) < 2 || ! in_array( $field['default'] ?? null, array_column( $options, 'value' ), true ) ) {
			return null;
		}

		$clean = array(
			'id'      => $id,
			'type'    => $field['type'],
			'label'   => $label,
			'options' => $options,
			'default' => $field['default'],
		);

		if ( isset( $field['help'] ) && is_string( $field['help'] ) ) {
			$clean['help'] = $field['help'];
		}

		return $clean;
	}

	/**
	 * Keep the options with a string value and label, first value wins.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $options The raw options.
	 * @return array<int, array{value: string, label: string}> The clean options.
	 */
	private function options( $options ): array {
		if ( ! is_array( $options ) ) {
			return array();
		}

		$byValue = array();
		foreach ( $options as $option ) {
			if ( ! is_array( $option ) || ! is_string( $option['value'] ?? null ) || ! is_string( $option['label'] ?? null ) || '' === $option['label'] ) {
				continue;
			}

			if ( ! isset( $byValue[ $option['value'] ] ) ) {
				$byValue[ $option['value'] ] = array(
					'value' => $option['value'],
					'label' => $option['label'],
				);
			}
		}

		return array_values( $byValue );
	}
}
