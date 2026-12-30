<?php
/**
 * Catalog payment model — hide Fena when order currency has no configured bank.
 */
class ModelExtensionPaymentFena extends Model
{
    public function getMethod($address, $total)
    {
        $this->load->language('extension/payment/fena');

        require_once DIR_SYSTEM . 'library/fena/bank_account_helper.php';

        $query = $this->db->query(
            "SELECT * FROM `" . DB_PREFIX . "zone_to_geo_zone` WHERE `geo_zone_id` = '" . (int) $this->config->get('payment_fena_geo_zone_id') . "' AND `country_id` = '" . (int) $address['country_id'] . "' AND (`zone_id` = '" . (int) $address['zone_id'] . "' OR `zone_id` = '0')"
        );

        $status = true;

        if ($this->config->get('payment_fena_total') > 0 && $this->config->get('payment_fena_total') > $total) {
            $status = false;
        } elseif ($this->config->get('payment_fena_geo_zone_id') && !$query->num_rows) {
            $status = false;
        }

        // Currency gate: only offer Fena when a matching bank is configured.
        if ($status) {
            $currency = !empty($this->session->data['currency'])
                ? $this->session->data['currency']
                : $this->config->get('config_currency');

            if (!FenaBankAccountHelper::isAvailableForCurrency($this->config, $currency)) {
                $status = false;
            }
        }

        $methodData = array();

        if ($status) {
            $title = $this->config->get('payment_fena_title');
            if ($title === null || $title === '') {
                $title = $this->language->get('text_title');
            }

            $methodData = array(
                'code'       => 'fena',
                'title'      => $title,
                'terms'      => '',
                'sort_order' => $this->config->get('payment_fena_sort_order'),
            );
        }

        return $methodData;
    }
}
