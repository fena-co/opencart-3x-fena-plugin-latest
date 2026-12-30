<?php
/**
 * Customer return URL after Fena payment.
 */
class ControllerCheckoutResponse extends Controller
{
    public function index()
    {
        $this->load->model('checkout/order');

        $status = isset($this->request->get['status']) ? (string) $this->request->get['status'] : '';
        $orderId = isset($this->request->get['order_id']) ? (int) $this->request->get['order_id'] : 0;

        if ($orderId <= 0 && !empty($this->session->data['order_id'])) {
            $orderId = (int) $this->session->data['order_id'];
        }

        $statusMap = array(
            'paid'     => array('id' => (int) $this->config->get('payment_fena_paid_status_id'), 'redirect' => 'checkout/success'),
            'rejected' => array('id' => (int) $this->config->get('payment_fena_rejected_status_id'), 'redirect' => 'checkout/failure'),
            'sent'     => array('id' => (int) $this->config->get('payment_fena_sent_status_id'), 'redirect' => 'checkout/checkout'),
            'refunded' => array('id' => (int) $this->config->get('payment_fena_refunded_status_id'), 'redirect' => 'checkout/success'),
        );

        if ($orderId > 0 && isset($statusMap[$status]) && $statusMap[$status]['id'] > 0) {
            $statusId = $statusMap[$status]['id'];
            $checkOrder = "SELECT * FROM `" . DB_PREFIX . "order_history` WHERE `order_id` = '" . (int) $orderId . "' AND `order_status_id` = '" . (int) $statusId . "' LIMIT 1";
            $query = $this->db->query($checkOrder);

            if (empty($query->rows)) {
                $this->model_checkout_order->addOrderHistory($orderId, $statusId, 'Customer returned from Fena: ' . $status);
            }

            $this->response->redirect($this->url->link($statusMap[$status]['redirect'], '', true));
            return;
        }

        if ($status === 'paid') {
            $this->response->redirect($this->url->link('checkout/success', '', true));
            return;
        }

        $this->response->redirect($this->url->link('checkout/checkout', '', true));
    }
}
