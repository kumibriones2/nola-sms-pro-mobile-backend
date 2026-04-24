<?php

require_once __DIR__ . '/../webhook/firestore_client.php';

use Google\Cloud\Core\Timestamp;

class CreditManager
{
    private $db;
    private $globalPricing = null;

    public function __construct()
    {
        $this->db = get_firestore();
    }

    public function get_global_pricing(): array
    {
        if ($this->globalPricing !== null) {
            return $this->globalPricing;
        }

        $docRef = $this->db
            ->collection('admin_config')
            ->document('global_pricing');

        $snapshot = $docRef->snapshot();

        if ($snapshot->exists()) {
            $data = $snapshot->data();

            $this->globalPricing = [
                'provider_cost' => (float)($data['provider_cost'] ?? 0.02),
                'charged' => (float)($data['charged'] ?? 0.05)
            ];
        } else {
            $this->globalPricing = [
                'provider_cost' => 0.02,
                'charged' => 0.05
            ];
        }

        return $this->globalPricing;
    }

    public static function calculateRequiredCredits(
        string $message,
        int $num_recipients = 1
    ): int {
        if (empty($message)) {
            return 0;
        }

        $gsm7_basic = '@£$¥èéùìòÇ'
            . "\n"
            . 'Øø'
            . "\r"
            . 'ÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !"#¤%&\'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà';

        $gsm7_extension = '^{}\\[]~|€';

        $is_unicode = false;
        $gsm7_length = 0;

        $len = mb_strlen($message,'UTF-8');

        for ($i=0;$i<$len;$i++) {
            $char = mb_substr($message,$i,1,'UTF-8');

            if (mb_strpos($gsm7_basic,$char,0,'UTF-8') !== false) {
                $gsm7_length += 1;
            }
            elseif (mb_strpos($gsm7_extension,$char,0,'UTF-8') !== false) {
                $gsm7_length += 2;
            }
            else {
                $is_unicode = true;
                break;
            }
        }

        if ($is_unicode) {
            $segments = $len <= 70
                ? 1
                : ceil($len/67);
        }
        else {
            $segments = $gsm7_length <=160
                ? 1
                : ceil($gsm7_length/153);
        }

        return (int)max(1,$segments) * $num_recipients;
    }

    public function get_balance($account_id='default')
    {
        $docRef = $this->get_account_ref($account_id);
        $snapshot = $docRef->snapshot();

        if ($snapshot->exists()) {
            return (int)($snapshot->data()['credit_balance'] ?? 0);
        }

        return 0;
    }

    public function deduct_subaccount_only(
        string $location_id,
        string $agency_id,
        int $amount,
        string $reference_id,
        string $description,
        ?float $provider_cost=null,
        ?float $charged=null,
        string $provider='semaphore'
    ): array {

        $pricing = $this->get_global_pricing();

        $provider_cost = $provider_cost !== null
            ? $provider_cost
            : $pricing['provider_cost'];

        $charged = $charged !== null
            ? $charged
            : $pricing['charged'];

        if ($amount <=0) {
            return [
                'success'=>true,
                'balance_after'=>$this->get_balance($location_id)
            ];
        }

        $subaccountRef = $this->get_account_ref($location_id);

        $transactionRef = $this->db
            ->collection('credit_transactions')
            ->newDocument();

        $now = new \DateTimeImmutable();
        $ts = new Timestamp($now);

        $profit = round(
            $charged - $provider_cost,
            4
        );

        $result = $this->db->runTransaction(
            function($transaction) use (
                $subaccountRef,
                $transactionRef,
                $amount,
                $reference_id,
                $description,
                $agency_id,
                $provider_cost,
                $charged,
                $profit,
                $provider,
                $ts
            ) {

                $snap = $transaction->snapshot(
                    $subaccountRef
                );

                $current_balance = $snap->exists()
                    ? (int)($snap->data()['credit_balance'] ?? 0)
                    : 0;

                if ($current_balance < $amount) {
                    return [
                        'success'=>false,
                        'error'=>'insufficient_credits'
                    ];
                }

                $new_balance = $current_balance - $amount;

                $transaction->set(
                    $subaccountRef,
                    [
                        'credit_balance'=>$new_balance,
                        'updated_at'=>$ts,
                    ],
                    ['merge'=>true]
                );

                $transaction->create(
                    $transactionRef,
                    [
                        'transaction_id'=>$transactionRef->id(),
                        'account_id'=>$subaccountRef->id(),
                        'agency_id'=>$agency_id,
                        'wallet_scope'=>'subaccount',
                        'type'=>'sms_usage',
                        'deducted_from'=>'subaccount',
                        'amount'=>-$amount,
                        'balance_after'=>$new_balance,
                        'provider_cost'=>$provider_cost,
                        'charged'=>$charged,
                        'profit'=>$profit,
                        'provider'=>$provider,
                        'reference_id'=>$reference_id,
                        'description'=>$description,
                        'created_at'=>$ts,
                    ]
                );

                return [
                    'success'=>true,
                    'balance_after'=>$new_balance
                ];
            }
        );

        if (
            is_array($result)
            && !($result['success'] ?? false)
        ) {
            throw new Exception(
                json_encode($result)
            );
        }

        return $result;
    }

    private function get_account_ref($account_id)
    {
        $account_id = trim((string)$account_id);

        if (
            $account_id==='default'
            || empty($account_id)
        ) {
            return $this->db
                ->collection('accounts')
                ->document('default');
        }

        $docId = (
            strpos($account_id,'ghl_')===0
        )
            ? $account_id
            : 'ghl_' . preg_replace(
                '/[^a-zA-Z0-9_-]/',
                '_',
                $account_id
            );

        return $this->db
            ->collection('integrations')
            ->document($docId);
    }
}
