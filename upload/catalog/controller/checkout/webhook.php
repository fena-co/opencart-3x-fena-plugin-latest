<?php
/**
 * Webhook — update order from Fena payment notifications.
 */
class ControllerCheckoutWebhook extends Controller
{
    public function index()
    {
        require_once DIR_SYSTEM . 'library/fena/webhook_signature.php';

        $raw = file_get_contents('php://input');
        $log = new Log('fena.log');
        $log->write($raw);

        if (!is_string($raw) || $raw === '' || !FenaWebhookSignature::verify($raw)) {
            $this->response->addHeader('HTTP/1.1 401 Unauthorized');
            $this->response->setOutput('invalid signature');
            return;
        }

        $data = json_decode($raw, true);

        if (!is_array($data) || empty($data['reference']) || empty($data['status'])) {
            $this->response->addHeader('HTTP/1.1 400 Bad Request');
            $this->response->setOutput('invalid payload');
            return;
        }

        $orderId = (int) $data['reference'];
        $status  = (string) $data['status'];
        $txn     = isset($data['transaction']) ? (string) $data['transaction'] : '';

        $this->load->model('checkout/order');

        $message = $txn !== '' ? ('Transaction ID: ' . $txn) : 'Fena webhook: ' . $status;

        $statusMap = array(
            'paid'     => (int) $this->config->get('payment_fena_paid_status_id'),
            'sent'     => (int) $this->config->get('payment_fena_sent_status_id'),
            'rejected' => (int) $this->config->get('payment_fena_rejected_status_id'),
            'refunded' => (int) $this->config->get('payment_fena_refunded_status_id'),
        );

        if (!isset($statusMap[$status]) || $statusMap[$status] <= 0) {
            $this->response->setOutput('ignored');
            return;
        }

        $statusId = $statusMap[$status];

        $checkOrder = "SELECT * FROM `" . DB_PREFIX . "order_history` WHERE `order_id` = '" . (int) $orderId . "' AND `order_status_id` = '" . (int) $statusId . "' LIMIT 1";
        $query = $this->db->query($checkOrder);

        if (empty($query->rows)) {
            $this->model_checkout_order->addOrderHistory($orderId, $statusId, $message);
        }

        $this->response->setOutput('ok');
    }
}
