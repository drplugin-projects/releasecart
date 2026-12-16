<?php
/**
 * Downloads list template.
 *
 * Theme override: {theme}/releasecart/components/downloads-list.php.
 *
 * @package DrPlugin\WP\ReleaseCart
 *
 * @var array<string, mixed> $data {
 *     @type string $state View state.
 *     @type string $title Optional heading.
 *     @type string $login_url Login link.
 *     @type bool $show_updates Show updates.
 *     @type array<int, array<string, mixed>> $downloads Download entries with at least one link.
 *     @type array<int, array<string, mixed>> $unavailable_downloads Entries whose files are all past their limit or expiry (since 1.2.0).
 *     @type array<int, array<string, mixed>> $updates Update entries.
 * }
 */

defined( 'ABSPATH' ) || exit;

$releasecart_entries = array_merge( $data['downloads'], $data['unavailable_downloads'] ?? array() );
?>
<div class="releasecart-component releasecart-downloads-list">
	<?php if ( '' !== $data['title'] ) : ?>
		<h2 class="releasecart-downloads-list__title"><?php echo esc_html( $data['title'] ); ?></h2>
	<?php endif; ?>

	<?php if ( 'logged_out' === $data['state'] ) : ?>

		<p class="releasecart-downloads-list__prompt">
			<?php echo esc_html__( 'Please log in to view your downloads.', 'releasecart' ); ?>
		</p>
		<a class="releasecart-downloads-list__login" href="<?php echo esc_url( $data['login_url'] ); ?>">
			<?php echo esc_html__( 'Log in', 'releasecart' ); ?>
		</a>

	<?php elseif ( 'empty' === $data['state'] ) : ?>

		<p class="releasecart-downloads-list__empty">
			<?php echo esc_html__( 'You have no downloads yet.', 'releasecart' ); ?>
		</p>

	<?php else : ?>

		<?php if ( array() !== $releasecart_entries ) : ?>
			<ul class="releasecart-downloads-list__products">
				<?php foreach ( $releasecart_entries as $releasecart_entry ) : ?>
					<li class="releasecart-downloads-list__product">
						<h3 class="releasecart-downloads-list__product-name">
							<?php echo esc_html( (string) $releasecart_entry['product_name'] ); ?>
						</h3>
						<ul class="releasecart-downloads-list__files">
							<?php foreach ( $releasecart_entry['files'] as $releasecart_file ) : ?>
								<li class="releasecart-downloads-list__file">
									<a
										class="releasecart-downloads-list__file-link"
										href="<?php echo esc_url( (string) $releasecart_file['download_url'] ); ?>"
										download
									>
										<?php echo esc_html( (string) $releasecart_file['label'] ); ?>
									</a>
									<?php if ( isset( $releasecart_file['downloads_left'] ) ) : ?>
										<span class="releasecart-downloads-list__file-note">
											<?php
											printf(
												/* translators: %s: the number of downloads left. */
												esc_html( _n( '%s download left', '%s downloads left', (int) $releasecart_file['downloads_left'], 'releasecart' ) ),
												esc_html( number_format_i18n( (int) $releasecart_file['downloads_left'] ) )
											);
											?>
										</span>
									<?php endif; ?>
									<?php if ( ! empty( $releasecart_file['available_until'] ) ) : ?>
										<span class="releasecart-downloads-list__file-note">
											<?php
											printf(
												/* translators: %s: a date. */
												esc_html__( 'Available until %s', 'releasecart' ),
												esc_html( (string) wp_date( (string) get_option( 'date_format' ), (int) strtotime( (string) $releasecart_file['available_until'] ) ) )
											);
											?>
										</span>
									<?php endif; ?>
								</li>
							<?php endforeach; ?>
							<?php foreach ( $releasecart_entry['unavailable'] ?? array() as $releasecart_file ) : ?>
								<li class="releasecart-downloads-list__file releasecart-downloads-list__file--unavailable">
									<span class="releasecart-downloads-list__file-label">
										<?php echo esc_html( (string) $releasecart_file['label'] ); ?>
									</span>
									<span class="releasecart-downloads-list__file-note">
										<?php
										echo 'limit' === ( $releasecart_file['reason'] ?? '' )
											? esc_html__( 'Download limit reached', 'releasecart' )
											: esc_html__( 'No longer available', 'releasecart' );
										?>
									</span>
								</li>
							<?php endforeach; ?>
						</ul>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>

		<?php if ( $data['show_updates'] && array() !== $data['updates'] ) : ?>
			<section class="releasecart-downloads-list__updates">
				<h3 class="releasecart-downloads-list__updates-title">
					<?php echo esc_html__( 'Updates', 'releasecart' ); ?>
				</h3>
				<ul class="releasecart-downloads-list__update-items">
					<?php foreach ( $data['updates'] as $releasecart_update ) : ?>
						<li class="releasecart-downloads-list__update">
							<span class="releasecart-downloads-list__update-product">
								<?php echo esc_html( (string) $releasecart_update['product_name'] ); ?>
							</span>
							<span class="releasecart-downloads-list__update-version">
								<?php
								printf(
									/* translators: %s: a release version number, e.g. 1.4.0. */
									esc_html__( 'Version %s', 'releasecart' ),
									esc_html( (string) $releasecart_update['version'] )
								);
								?>
							</span>
							<a
								class="releasecart-downloads-list__update-link"
								href="<?php echo esc_url( (string) $releasecart_update['download_url'] ); ?>"
								download
							>
								<?php echo esc_html__( 'Download update', 'releasecart' ); ?>
							</a>
						</li>
					<?php endforeach; ?>
				</ul>
			</section>
		<?php endif; ?>

	<?php endif; ?>
</div>
