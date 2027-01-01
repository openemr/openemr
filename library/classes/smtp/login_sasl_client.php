<?php

// phpcs:disable PSR1.Classes.ClassDeclaration.MissingNamespace,Squiz.Classes.ValidClassName.NotPascalCase -- bundled SASL class, removed by #16801

/*
 * login_sasl_client.php
 *
 * @(#) $Id$
 *
 */

define("SASL_LOGIN_STATE_START", 0);
define("SASL_LOGIN_STATE_IDENTIFY_USER", 1);
define("SASL_LOGIN_STATE_IDENTIFY_PASSWORD", 2);
define("SASL_LOGIN_STATE_DONE", 3);

/**
 * @deprecated since 8.7.0; use MyMailer, or phpmailer/phpmailer directly.
 *             Nothing in OpenEMR calls it. Scheduled for removal no earlier than 8.8.0.
 */
class login_sasl_client_class
{
    public $credentials = [];
    public $state = SASL_LOGIN_STATE_START;

    public function Initialize(&$client): int
    {
        return(1);
    }

    public function Start(&$client, &$message, &$interactions)
    {
        if ($this->state != SASL_LOGIN_STATE_START) {
            $client->error = "LOGIN authentication state is not at the start";
            return(SASL_FAIL);
        }
        $this->credentials = [
            "user" => "",
            "password" => "",
            "realm" => ""
        ];
        $defaults = [
            "realm" => ""
        ];
        $status = $client->GetCredentials($this->credentials, $defaults, $interactions);
        if ($status == SASL_CONTINUE) {
            $this->state = SASL_LOGIN_STATE_IDENTIFY_USER;
        }
        unset($message);
        return($status);
    }

    public function Step(&$client, $response, &$message, &$interactions): int
    {
        switch ($this->state) {
            case SASL_LOGIN_STATE_IDENTIFY_USER:
                $message = $this->credentials["user"] . (strlen((string) $this->credentials["realm"]) ? "@" . $this->credentials["realm"] : "");
                $this->state = SASL_LOGIN_STATE_IDENTIFY_PASSWORD;
                break;
            case SASL_LOGIN_STATE_IDENTIFY_PASSWORD:
                $message = $this->credentials["password"];
                $this->state = SASL_LOGIN_STATE_DONE;
                break;
            case SASL_LOGIN_STATE_DONE:
                $client->error = "LOGIN authentication was finished without success";
                break;
            default:
                $client->error = "invalid LOGIN authentication step state";
                return(SASL_FAIL);
        }
        return(SASL_CONTINUE);
    }
}
