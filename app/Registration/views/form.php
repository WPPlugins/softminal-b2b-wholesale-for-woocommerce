<?php
/**
 * The B2B registration form.
 *
 * Rendered by both the shortcode and the block, so there is one form to keep
 * correct. Every value is escaped on output; the POST handler sanitises on the
 * way in.
 *
 * @var string $formAction
 */

namespace SoftminalB2B\Registration;

if (!defined('ABSPATH')) {
    exit;
}

// This file is a template partial included in method scope; its locals are not
// global variables.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

$errors = RegistrationForm::errors();
$posted = static function (string $key): string {
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Redisplaying the submitted value; the handler verifies the nonce.
    return isset($_POST['smb2b_' . $key]) ? esc_attr(sanitize_text_field(wp_unslash($_POST['smb2b_' . $key]))) : '';
};

// Passed in from RegistrationForm::render(): the active form's schema + id.
/** @var array<string, mixed> $schema */
/** @var int $formDbId */
$schema          = isset($schema) && is_array($schema) ? $schema : [];
$formDbId        = isset($formDbId) ? (int) $formDbId : 0;
$previewing      = !empty($previewing);
$captchaProvider = isset($captchaProvider) ? (string) $captchaProvider : 'none';
?>
<form class="<?php echo esc_attr(FormRenderer::containerClass($schema)); ?>" method="post" enctype="multipart/form-data">
	<?php if (!empty($errors)) : ?>
		<div class="smb2b-notice smb2b-notice--error" role="alert" tabindex="-1">
			<strong><?php esc_html_e('Please fix the following:', 'softminal-b2b-wholesale-for-woocommerce'); ?></strong>
			<ul>
				<?php foreach ($errors as $error) : ?>
					<li><?php echo esc_html($error); ?></li>
				<?php endforeach; ?>
			</ul>
		</div>
	<?php endif; ?>

	<?php
	// Account + business + custom fields, all rendered from the saved builder
	// schema by
	// dispatching each field to its FieldTypeRegistry handler — the same
	// renderer the admin live-preview uses, so the two can never drift.
	// Each handler escapes its own output.
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Handler-escaped markup.
	echo FormRenderer::renderFields($schema, ['values' => RegistrationForm::postedValues()]);
	?>

	<?php
	// Honeypot. Hidden from people and from screen readers, but left in the
	// tab order's reach for bots that fill everything in.
	?>
	<div class="smb2b-register__hp" aria-hidden="true">
		<label for="<?php echo esc_attr(RegistrationForm::honeypotName()); ?>"><?php esc_html_e('Leave this field empty', 'softminal-b2b-wholesale-for-woocommerce'); ?></label>
		<input
			type="text"
			id="<?php echo esc_attr(RegistrationForm::honeypotName()); ?>"
			name="<?php echo esc_attr(RegistrationForm::honeypotName()); ?>"
			value=""
			tabindex="-1"
			autocomplete="off"
		>
	</div>

	<input type="hidden" name="<?php echo esc_attr(RegistrationForm::timestampName()); ?>" value="<?php echo esc_attr((string) time()); ?>">
	<input type="hidden" name="smb2b_form_id" value="<?php echo esc_attr((string) $formDbId); ?>">
	<input type="hidden" name="smb2b_form_sig" value="<?php echo esc_attr(RegistrationForm::formSignature((int) $formDbId)); ?>">
	<?php echo RegistrationForm::nonceField(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_nonce_field returns escaped markup. ?>

	<?php if ($captchaProvider !== 'none') {
		echo Captcha::widget($captchaProvider); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- widget markup is built + escaped in Captcha::widget().
	} ?>

	<?php // Submit button honours the builder's label + alignment. Disabled in
	// preview so previewing never creates an account.
	echo FormRenderer::renderSubmit($schema, $previewing ? ['previewing' => true] : []); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Renderer-escaped markup. ?>
</form>
