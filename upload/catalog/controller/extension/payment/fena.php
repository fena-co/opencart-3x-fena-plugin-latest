<?php
/**
 * Catalog payment controller — resolve bank by order currency and pass currency to Fena.
 */
class ControllerExtensionPaymentFena extends Controller
{
    public function index()
    {
        $this->load->language('extension/payment/fena');
        $this->load->model('checkout/order');

        $data['text_testing'] = '';
        $data['Endpoint'] = 'Production';

        $data['payment_fena_title'] = $this->config->get('payment_fena_title');
        $data['payment_fena_description'] = $this->config->get('payment_fena_description');
        $data['button_confirm'] = $this->language->get('button_confirm');
        $data['text_loading'] = $this->language->get('text_loading');

        return $this->load->view('extension/payment/fena', $data);
    }

    public function callback()
    {
        $this->load->language('extension/payment/fena');
        $this->load->model('checkout/order');

        require_once DIR_SYSTEM . 'library/fena/bank_account_helper.php';

        $json = array();

        if (empty($this->session->data['order_id'])) {
            $this->response->addHeader('Content-Type: application/json');
            $this->response->setOutput(json_encode(array('error' => $this->language->get('error_order'))));
            return;
        }

        $orderInfo = $this->model_checkout_order->getOrder($this->session->data['order_id']);

        if (!$orderInfo) {
            $this->response->addHeader('Content-Type: application/json');
            $this->response->setOutput(json_encode(array('error' => $this->language->get('error_order'))));
            return;
        }

        try {
            $orderCurrency = strtoupper((string) $orderInfo['currency_code']);
            if ($orderCurrency === '') {
                $orderCurrency = !empty($this->session->data['currency'])
                    ? strtoupper($this->session->data['currency'])
                    : 'GBP';
            }

            $mode = FenaBankAccountHelper::getMode($this->config);
            $paymentCurrency = FenaBankAccountHelper::resolvePaymentCurrency($mode, $orderCurrency);
            $enabled = FenaBankAccountHelper::getEnabledCurrencies($this->config);

            if ($paymentCurrency === null || !in_array($paymentCurrency, $enabled, true)) {
                $this->response->addHeader('Content-Type: application/json');
                $this->response->setOutput(json_encode(array(
                    'error' => sprintf($this->language->get('error_currency'), $orderCurrency),
                )));
                return;
            }

            $map = FenaBankAccountHelper::getBankAccountsMap($this->config);
            $bankCurrency = FenaBankAccountHelper::resolveBankCurrency($mode, $orderCurrency);
            $bankId = $bankCurrency !== null
                ? FenaBankAccountHelper::resolveBankAccountId($map, $bankCurrency)
                : null;

            if ($bankId === null) {
                $this->response->addHeader('Content-Type: application/json');
                $this->response->setOutput(json_encode(array(
                    'error' => sprintf($this->language->get('error_bank'), $paymentCurrency),
                )));
                return;
            }

            $amount = $this->currency->format($orderInfo['total'], $orderInfo['currency_code'], $orderInfo['currency_value'], false);
            $finalAmount = number_format((float) str_replace(',', '', (string) $amount), 2, '.', '');

            if ((float) $finalAmount < 0.01) {
                $this->response->addHeader('Content-Type: application/json');
                $this->response->setOutput(json_encode(array('error' => $this->language->get('error_amount'))));
                return;
            }

            $fenaApi = html_entity_decode($this->config->get('payment_fena_api'), ENT_QUOTES, 'UTF-8');
            $fenaSecret = html_entity_decode($this->config->get('payment_fena_secret'), ENT_QUOTES, 'UTF-8');

            $fenaCustName = trim($orderInfo['firstname'] . ' ' . $orderInfo['lastname']);
            $fenaEmail = $orderInfo['email'];

            $addressLine1 = $orderInfo['shipping_address_1'] ?: $orderInfo['payment_address_1'];
            $addressLine2 = $orderInfo['shipping_address_2'] ?: $orderInfo['payment_address_2'];
            $zipCode = $orderInfo['shipping_postcode'] ?: $orderInfo['payment_postcode'];
            $city = $orderInfo['shipping_city'] ?: $orderInfo['payment_city'];
            $countryRaw = !empty($orderInfo['shipping_iso_code_2'])
                ? $orderInfo['shipping_iso_code_2']
                : (!empty($orderInfo['payment_iso_code_2']) ? $orderInfo['payment_iso_code_2'] : $orderInfo['payment_country']);
            $country = FenaBankAccountHelper::normalizeCountry($countryRaw);

            $baseUrl = $this->config->get('config_secure')
                ? $this->config->get('config_ssl')
                : $this->config->get('config_url');
            if (!$baseUrl) {
                $baseUrl = $this->config->get('config_url');
            }
            $redirectUrl = rtrim((string) $baseUrl, '/') . '/index.php?route=checkout/response';

            $reference = (string) $this->session->data['order_id'];
            if (strlen($reference) > 12) {
                $reference = substr($reference, -12);
            }

            $url = 'https://epos.api.stage-gcp.fena.co/open/payments/single/create-and-process';

            $deliveryAddress = array(
                'addressLine1' => $addressLine1,
                'addressLine2' => $addressLine2,
                'zipCode'      => $zipCode,
                'city'         => $city,
                'country'      => $country,
            );

            $payload = array(
                'reference'         => $reference,
                'amount'            => $finalAmount,
                'currency'          => $paymentCurrency,
                'bankAccount'       => $bankId,
                'customerName'      => $fenaCustName,
                'customerEmail'     => $fenaEmail,
                'customRedirectUrl' => $redirectUrl,
                'type'              => 'link',
                'deliveryAddress'   => $deliveryAddress,
            );

            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_HTTPHEADER, array(
                'integration-id: ' . $fenaApi,
                'secret-key: ' . $fenaSecret,
                'Content-Type: application/json',
            ));
            curl_setopt($ch, CURLOPT_POST, 1);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 60);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

            $response = curl_exec($ch);
            $curlErr = curl_error($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($response === false) {
                $this->log->write('Fena payment cURL error: ' . $curlErr);
                $this->response->addHeader('Content-Type: application/json');
                $this->response->setOutput(json_encode(array('error' => $this->language->get('error_payment'))));
                return;
            }

            $array = json_decode($response, true);
            $link = isset($array['result']['link']) ? $array['result']['link'] : '';

            if ($httpCode >= 400 || $link === '') {
                $apiMsg = isset($array['message']) ? $array['message'] : (isset($array['error']) ? $array['error'] : 'HTTP ' . $httpCode);
                $this->log->write('Fena payment create failed: ' . print_r($array, true));

                $error = $this->language->get('error_payment');
                if (is_string($apiMsg) && (stripos($apiMsg, 'currency') !== false || stripos($apiMsg, 'EU not') !== false)) {
                    $error = $this->language->get('error_currency_env');
                }

                $this->response->addHeader('Content-Type: application/json');
                $this->response->setOutput(json_encode(array('error' => $error)));
                return;
            }

            // Mark order awaiting payment if a sent status is configured.
            $sentStatus = (int) $this->config->get('payment_fena_sent_status_id');
            if ($sentStatus > 0) {
                $this->model_checkout_order->addOrderHistory(
                    $this->session->data['order_id'],
                    $sentStatus,
                    'Redirected to Fena (' . $paymentCurrency . ' / bank ' . $bankId . ')',
                    false
                );
            }

            // OC3 checkout JS historically expects a bare redirect URL string.
            $this->response->setOutput($link);
        } catch (Exception $e) {
            $this->log->write('Fena payment exception: ' . $e->getMessage());
            $this->response->addHeader('Content-Type: application/json');
            $this->response->setOutput(json_encode(array('error' => $this->language->get('error_payment'))));
        }
    }
}
