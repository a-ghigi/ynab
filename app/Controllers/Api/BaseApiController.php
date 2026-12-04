<?php

namespace App\Controllers\Api;

use App\Libraries\EnableBanking\EnableBankingException;
use App\Libraries\Ynab\YnabException;
use CodeIgniter\API\ResponseTrait;
use CodeIgniter\Controller;
use DomainException;
use InvalidArgumentException;
use Throwable;

abstract class BaseApiController extends Controller
{
    use ResponseTrait;

    protected $format = 'json';

    /**
     * Maps domain exceptions to JSON error responses.
     */
    protected function handle(callable $fn)
    {
        try {
            return $fn();
        } catch (InvalidArgumentException $e) {
            return $this->failValidationErrors($e->getMessage());
        } catch (DomainException $e) {
            return $this->fail($e->getMessage(), 409);
        } catch (YnabException $e) {
            $status = in_array($e->getHttpStatus(), [401, 404, 429], true) ? $e->getHttpStatus() : 502;

            return $this->fail($e->getMessage(), $status);
        } catch (EnableBankingException $e) {
            return $this->fail($e->getMessage(), in_array($e->getCode(), [401, 403, 404, 429], true) ? $e->getCode() : 502);
        } catch (Throwable $e) {
            log_message('error', (string) $e);

            return $this->failServerError('Errore interno');
        }
    }
}
