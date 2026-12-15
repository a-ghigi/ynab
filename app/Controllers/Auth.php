<?php

namespace App\Controllers;

use App\Libraries\Auth\TooManyAttempts;
use InvalidArgumentException;

/**
 * Login, logout and password change with a link sent by email.
 */
class Auth extends BaseController
{
    private const RESET_TOKEN = 'auth_reset_token';

    /** Same answer whether the address is known or not. */
    private const LINK_SENT = 'Se l\'indirizzo è registrato, riceverai a breve un\'email con il link per cambiare la password. Il link vale %d minuti.';

    public function loginForm()
    {
        $auth = service('auth');
        if ($auth->user() !== null || $auth->loginFromRemember($this->request, $this->response)) {
            return $this->afterLogin();
        }

        return view('auth/login', ['title' => 'Accedi']);
    }

    public function login()
    {
        $email    = (string) $this->request->getPost('email');
        $password = (string) $this->request->getPost('password');
        $remember = $this->request->getPost('remember') === '1';

        try {
            $ok = service('auth')->attempt($email, $password, $remember, $this->request->getIPAddress(), $this->response);
        } catch (TooManyAttempts $e) {
            return redirect()->to(site_url('login'))->withInput()->with('error', $e->getMessage());
        }

        if (! $ok) {
            return redirect()->to(site_url('login'))->withInput()->with('error', 'Email o password non corretti.');
        }

        return $this->afterLogin();
    }

    public function logout()
    {
        service('auth')->logout($this->request, $this->response);

        return redirect()->to(site_url('login'))->with('message', 'Sei uscito.');
    }

    public function forgotForm()
    {
        return view('auth/forgot', ['title' => 'Password dimenticata']);
    }

    public function forgot()
    {
        $email = trim((string) $this->request->getPost('email'));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return redirect()->to(site_url('password/forgot'))->withInput()->with('error', 'Scrivi un indirizzo email valido.');
        }

        try {
            service('auth')->sendResetLink($email, $this->request->getIPAddress());
        } catch (TooManyAttempts $e) {
            return redirect()->to(site_url('password/forgot'))->withInput()->with('error', $e->getMessage());
        }

        return redirect()->to(site_url('login'))->with('message', sprintf(self::LINK_SENT, config('Auth')->resetMinutes));
    }

    /**
     * The link in the email. The token moves to the session and the page reloads without it,
     * so it stays neither in the address bar nor in the history, and is never sent as Referer.
     */
    public function resetLink(string $token)
    {
        session()->set(self::RESET_TOKEN, $token);

        return redirect()->to(site_url('password/reset'));
    }

    public function resetForm()
    {
        $user = service('auth')->userForResetToken((string) session()->get(self::RESET_TOKEN));
        if ($user === null) {
            session()->remove(self::RESET_TOKEN);

            return redirect()->to(site_url('password/forgot'))->with('error', 'Il link non è valido o è scaduto. Chiedine uno nuovo.');
        }

        return view('auth/reset', [
            'title'     => 'Nuova password',
            'email'     => $user['email'],
            'minLength' => config('Auth')->passwordMinLength,
            'maxLength' => config('Auth')->passwordMaxLength,
        ]);
    }

    public function reset()
    {
        $password = (string) $this->request->getPost('password');
        if ($password !== (string) $this->request->getPost('password_confirm')) {
            return redirect()->to(site_url('password/reset'))->with('error', 'Le due password non coincidono.');
        }

        try {
            service('auth')->resetPassword((string) session()->get(self::RESET_TOKEN), $password);
        } catch (InvalidArgumentException $e) {
            return redirect()->to(site_url('password/reset'))->with('error', $e->getMessage());
        }

        session()->remove(self::RESET_TOKEN);
        service('auth')->logout($this->request, $this->response);

        return redirect()->to(site_url('login'))->with('message', 'Password cambiata. Accedi con la nuova password: le altre sessioni sono state chiuse.');
    }

    public function account()
    {
        return view('auth/account', ['title' => 'Account', 'user' => service('auth')->user()]);
    }

    /**
     * From the account page: the link goes to the user's own address, which proves they still
     * control it before the password changes.
     */
    public function sendOwnLink()
    {
        $user = service('auth')->user();

        try {
            service('auth')->sendResetLink($user['email'], $this->request->getIPAddress());
        } catch (TooManyAttempts $e) {
            return redirect()->to(site_url('account'))->with('error', $e->getMessage());
        }

        return redirect()->to(site_url('account'))->with('message', sprintf('Ti abbiamo inviato il link per cambiare la password a %s. Il link vale %d minuti.', $user['email'], config('Auth')->resetMinutes));
    }

    private function afterLogin()
    {
        $to = (string) session()->get('auth_return_to');
        session()->remove('auth_return_to');

        // a path of this site only (it was taken from a request to this site by the auth filter)
        if ($to === '' || preg_match('~^[a-z0-9/_\-.?=&%]+$~i', $to) !== 1 || str_contains($to, '//')) {
            $to = '';
        }

        return redirect()->to(site_url($to));
    }
}
