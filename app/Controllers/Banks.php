<?php

namespace App\Controllers;

use App\Libraries\EnableBanking\EnableBankingException;
use App\Models\BankAccountModel;
use Config\EnableBanking as EnableBankingConfig;
use InvalidArgumentException;

/**
 * Bank accounts read through Enable Banking: consent (link a bank) and list.
 */
class Banks extends BaseController
{
    /** Bank preselected in the "link a bank" form. */
    private const DEFAULT_BANK = 'Credit Agricole Cariparma';

    public function index()
    {
        $config = config(EnableBankingConfig::class);
        $banks  = [];
        $error  = null;

        if (service('enableBanking')->isConfigured()) {
            try {
                $banks = service('enableBanking')->getAspsps();
            } catch (EnableBankingException $e) {
                $error = $e->getMessage();
            }
        }

        $accounts = model(BankAccountModel::class)->listWithSession();

        return view('banks/index', [
            'configured'  => service('enableBanking')->isConfigured(),
            'config'      => $config,
            'accounts'    => array_values(array_filter($accounts, static fn (array $a): bool => empty($a['hidden']))),
            'hidden'      => array_values(array_filter($accounts, static fn (array $a): bool => ! empty($a['hidden']))),
            // buttons to order and hide the accounts, and the hidden ones, only when asked
            'edit'        => $this->request->getGet('edit') === '1',
            'banks'       => $banks,
            'defaultBank' => old('bank') ?? self::DEFAULT_BANK,
            'apiError'    => $error,
            // the bank redirects where the app does not answer (e.g. https on `spark serve`): the code must be pasted
            'pasteOpen'   => ! str_starts_with($config->redirect(), rtrim(site_url(), '/')),
        ]);
    }

    /**
     * Moves a linked account up or down in its list, hides it or shows it again.
     */
    public function account(int $id)
    {
        $accounts = model(BankAccountModel::class);
        if ($accounts->find($id) === null) {
            return redirect()->to('banks?edit=1')->with('error', 'Conto bancario non trovato');
        }

        match ((string) $this->request->getPost('action')) {
            'up'    => $accounts->move($id, -1),
            'down'  => $accounts->move($id, 1),
            'hide'  => $accounts->setHidden($id, true),
            'show'  => $accounts->setHidden($id, false),
            default => null,
        };

        return redirect()->to('banks?edit=1');
    }

    /**
     * Starts the consent: redirects to Enable Banking, which redirects back to banks/callback.
     */
    public function auth()
    {
        $bank = trim((string) $this->request->getPost('bank'));
        if ($bank === '') {
            return redirect()->back()->with('error', 'Scegliere la banca');
        }

        try {
            $max = null;
            foreach (service('enableBanking')->getAspsps() as $a) {
                if ($a['name'] === $bank) {
                    $max = $a['maximum_consent_validity'];
                }
            }
            service('enableBanking')->setPsu($this->request->getIPAddress(), (string) $this->request->getUserAgent());
            $state = bin2hex(random_bytes(16));
            $url   = service('enableBanking')->startAuth($bank, $state, $max);
        } catch (EnableBankingException $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }

        session()->set('enablebanking_state', $state);

        return redirect()->to($url);
    }

    /**
     * Redirect of Enable Banking after the consent: ?code=...&state=... or ?error=...
     */
    public function callback()
    {
        $error = (string) $this->request->getGet('error');
        if ($error !== '') {
            $desc = (string) $this->request->getGet('error_description');

            return redirect()->to('banks')->with('error', 'Autorizzazione non completata: ' . ($desc !== '' ? $desc : $error));
        }

        $expected = (string) session()->get('enablebanking_state');
        $state    = (string) $this->request->getGet('state');
        session()->remove('enablebanking_state');
        if ($expected === '' || ! hash_equals($expected, $state)) {
            return redirect()->to('banks')->with('error', 'Risposta della banca non attesa (state non valido): ricominciare il collegamento.');
        }

        return $this->createSession((string) $this->request->getGet('code'));
    }

    /**
     * Fallback when the redirect URL does not reach the app: the code is pasted by hand.
     */
    public function code()
    {
        $code = trim((string) $this->request->getPost('code'));
        // a whole redirect URL can be pasted too
        if (str_contains($code, 'code=')) {
            parse_str((string) parse_url($code, PHP_URL_QUERY), $query);
            $code = (string) ($query['code'] ?? '');
        }

        return $this->createSession($code);
    }

    private function createSession(string $code)
    {
        service('enableBanking')->setPsu($this->request->getIPAddress(), (string) $this->request->getUserAgent());

        if ($code === '' || strlen($code) > 512) {
            return redirect()->to('banks')->with('error', 'Codice di autorizzazione mancante o non valido');
        }

        try {
            $session  = service('enableBanking')->createSession($code);
            $accounts = service('bankSessions')->store($session);
        } catch (EnableBankingException|InvalidArgumentException $e) {
            return redirect()->to('banks')->with('error', $e->getMessage());
        }

        $bank = $session['aspsp']['name'] ?? 'Banca';
        if ($accounts === []) {
            return redirect()->to('banks')->with('error', "{$bank}: autorizzazione riuscita ma la banca non ha condiviso nessun conto. Ricollegala e, sul sito della banca, seleziona il conto o la carta da condividere.");
        }

        return redirect()->to('banks')->with('message', "{$bank} collegata: " . count($accounts) . ' conti disponibili per l\'import.');
    }
}
