<?php

declare(strict_types=1);
namespace Drupal\commerce_paymos\PluginForm;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Messenger\MessengerTrait;
use Drupal\Core\Url;
use Drupal\commerce_payment\PluginForm\PaymentGatewayFormBase;
use Drupal\commerce_paymos\Plugin\Commerce\PaymentGateway\Paymos;

/** The native payment operation supplies permissions and Form API CSRF protection. */
final class RefundForm extends PaymentGatewayFormBase {
  use MessengerTrait;

  private function submittedMode(array $form, FormStateInterface $form_state): mixed {
    $parents = $form['#parents'] ?? [];
    if (is_array($parents) && $parents !== []) {
      $values = $form_state->getValue($parents);
      return is_array($values) ? ($values['mode'] ?? NULL) : NULL;
    }
    return $form_state->getValue('mode');
  }

  public function buildConfigurationForm(array $form, FormStateInterface $form_state) {
    if (!$form_state->get('paymos_refund_token')) {
      $form_state->set('paymos_refund_token', \Drupal::service('uuid')->generate());
    }
    $lockedMode = $form_state->get('paymos_refund_mode');
    $form['#cache']['max-age'] = 0;
    $form['mode'] = [
      '#type' => 'radios',
      '#title' => $this->t('Refund type'),
      '#options' => ['full' => $this->t('Full refund'), 'overpayment' => $this->t('Refund overpayment')],
      '#default_value' => is_string($lockedMode) && $lockedMode !== '' ? $lockedMode : 'full',
      '#required' => TRUE,
    ];
    $operationId = $form_state->get('paymos_refund_operation');
    if ($operationId) {
      $intent = \Drupal::service('commerce_paymos.refund_store')->getIntent($operationId);
      $form['operation'] = [
        '#type' => 'item',
        '#title' => $this->t('Refund operation'),
        '#plain_text' => $operationId . ' / ' . $intent->cashState() . ' / ' . $intent->projectionState(),
      ];
      $form['operation_link'] = [
        '#type' => 'link',
        '#title' => $this->t('View on Paymos settings page'),
        '#url' => Url::fromRoute('commerce_paymos.connect', [], ['fragment' => 'paymos-refund-' . $operationId]),
      ];
      $form['mode']['#disabled'] = TRUE;
    }
    return $form;
  }

  public function validateConfigurationForm(array &$form, FormStateInterface $form_state) {
    $submitted = $this->submittedMode($form, $form_state);
    $lockedMode = $form_state->get('paymos_refund_mode');
    $mode = ($submitted === NULL && is_string($lockedMode) && $lockedMode !== '') ? $lockedMode : $submitted;
    if (!in_array($mode, ['full', 'overpayment'], TRUE)) {
      $form_state->setError($form['mode'], $this->t('Select either a full refund or an overpayment refund.'));
    }
    if ($lockedMode && $mode !== NULL && $lockedMode !== $mode) {
      $form_state->setError($form['mode'], $this->t('A refund request with a different mode is already in progress for this form.'));
    }
  }

  public function submitConfigurationForm(array &$form, FormStateInterface $form_state) {
    $gateway = $this->entity->getPaymentGateway();
    $plugin = $gateway ? $gateway->getPlugin() : NULL;
    if (!$plugin instanceof Paymos) {
      throw new \LogicException('paymos_wrong_gateway');
    }
    $token = (string) $form_state->get('paymos_refund_token');
    $mode = $form_state->get('paymos_refund_mode') ?: $this->submittedMode($form, $form_state);
    try {
      $intent = $plugin->requestRefund($this->entity, (string) $mode, $token, \Drupal::currentUser());
      $form_state->set('paymos_refund_mode', $intent->mode());
      $form_state->set('paymos_refund_operation', $intent->operationId());
      $this->messenger()->addStatus($this->t('Paymos refund request recorded. Check the operation status below.'));
    }
    catch (\Throwable $e) {
      // Lock mode only if a durable intent already exists for this token.
      try {
        $installation = (string) \Drupal::service('config.factory')->get('system.site')->get('uuid');
        $existing = $installation !== '' ? \Drupal::service('commerce_paymos.refund_store')->findByRequestToken($installation, $token) : NULL;
        if ($existing !== NULL) {
          $form_state->set('paymos_refund_mode', $existing->mode());
          $form_state->set('paymos_refund_operation', $existing->operationId());
        }
      }
      catch (\Throwable $ignored) {}
      $this->messenger()->addError($this->t('Could not complete the Paymos refund request. Review the payment and operation status before retrying.'));
    }
    $form_state->setRebuild();
  }
}
