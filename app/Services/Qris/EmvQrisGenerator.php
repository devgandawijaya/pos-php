<?php

namespace App\Services\Qris;

class EmvQrisGenerator
{
    /**
     * Generate a compliant EMVCo Indonesian QRIS payload string with CRC16 checksum.
     */
    public function generate(
        string $merchantName,
        string $merchantCity,
        string $nmid,
        string $subMerchantId,
        ?float $amount = null,
        ?string $referenceId = null,
        string $postalCode = '10110'
    ): string {
        $isDynamic = $amount !== null && $amount > 0;
        $cleanName = strtoupper(substr(preg_replace('/[^A-Za-z0-9 \-.,&]/', '', $merchantName) ?: 'TOKO QRIS', 0, 25));
        $cleanCity = strtoupper(substr(preg_replace('/[^A-Za-z0-9 \-]/', '', $merchantCity) ?: 'JAKARTA', 0, 15));
        $cleanPostal = preg_replace('/[^0-9]/', '', $postalCode) ?: '10110';
        $cleanNmid = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $nmid));
        $cleanSubId = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $subMerchantId), 0, 15));

        $masterAcquirerDomain = config('services.qris.master_merchant_id', 'ID.CO.QRIS.WWW');
        $panMerchant = '93600503000'.substr(str_pad($cleanNmid, 8, '0', STR_PAD_LEFT), -8);

        $tag26 = $this->tlv('00', $masterAcquirerDomain)
            .$this->tlv('01', $panMerchant)
            .$this->tlv('02', $cleanSubId ?: '0000000001')
            .$this->tlv('03', 'UME');

        $tag51 = $this->tlv('00', 'ID.CO.QRIS.WWW')
            .$this->tlv('02', $cleanNmid)
            .$this->tlv('03', 'UMI');

        $payload = $this->tlv('00', '01')
            .$this->tlv('01', $isDynamic ? '12' : '11')
            .$this->tlv('26', $tag26)
            .$this->tlv('51', $tag51)
            .$this->tlv('52', '5411')
            .$this->tlv('53', '360');

        if ($isDynamic) {
            $formattedAmount = fmod($amount, 1.0) === 0.0
                ? (string) (int) round($amount)
                : number_format($amount, 2, '.', '');
            $payload .= $this->tlv('54', $formattedAmount);
        }

        $payload .= $this->tlv('58', 'ID')
            .$this->tlv('59', $cleanName)
            .$this->tlv('60', $cleanCity)
            .$this->tlv('61', substr($cleanPostal, 0, 10));

        if ($referenceId) {
            $cleanRef = substr(preg_replace('/[^A-Za-z0-9\-_]/', '', $referenceId), 0, 25);
            if ($cleanRef !== '') {
                $payload .= $this->tlv('62', $this->tlv('01', $cleanRef));
            }
        }

        $payloadForCrc = $payload.'6304';

        return $payloadForCrc.$this->crc16($payloadForCrc);
    }

    private function tlv(string $tag, string $value): string
    {
        $len = str_pad((string) strlen($value), 2, '0', STR_PAD_LEFT);

        return $tag.$len.$value;
    }

    /**
     * Compute EMVCo CRC-16/CCITT-FALSE (Poly 0x1021, Init 0xFFFF).
     */
    public function crc16(string $data): string
    {
        $crc = 0xFFFF;
        $len = strlen($data);

        for ($i = 0; $i < $len; $i++) {
            $crc ^= (ord($data[$i]) << 8);
            for ($bit = 0; $bit < 8; $bit++) {
                if (($crc & 0x8000) !== 0) {
                    $crc = (($crc << 1) ^ 0x1021) & 0xFFFF;
                } else {
                    $crc = ($crc << 1) & 0xFFFF;
                }
            }
        }

        return strtoupper(str_pad(dechex($crc), 4, '0', STR_PAD_LEFT));
    }
}
