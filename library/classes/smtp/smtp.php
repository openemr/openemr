<?php

// phpcs:disable PSR1.Classes.ClassDeclaration.MissingNamespace,Squiz.Classes.ValidClassName.NotPascalCase -- bundled SMTP class, removed by #16801

/*
 * smtp.php
 *
 * @(#) $Header$
 *
 */

/**
 * @deprecated since 8.7.0; use MyMailer, or phpmailer/phpmailer directly.
 *             Nothing in OpenEMR calls it. Scheduled for removal no earlier than 8.8.0.
 */
class smtp_class
{
    public $user = "";
    public $realm = "";
    public $password = "";
    public $workstation = "";
    public $authentication_mechanism = "";
    public $host_name = "";
    public $host_port = 25;
    public $ssl = 0;
    public $localhost = "";
    public $timeout = 0;
    public $data_timeout = 0;
    public $direct_delivery = 0;
    public $error = "";
    public $debug = 0;
    public $html_debug = 0;
    public $esmtp = 1;
    public $esmtp_host = "";
    public $esmtp_extensions = [];
    public $maximum_piped_recipients = 100;
    public $exclude_address = "";
    public $getmxrr = "GetMXRR";
    public $pop3_auth_host = "";
    public $pop3_auth_port = 110;

    /* private variables - DO NOT ACCESS */

    public $state = "Disconnected";
    public $connection = 0;
    public $pending_recipients = 0;
    public $next_token = "";
    public $direct_sender = "";
    public $connected_domain = "";
    public $result_code;
    public $disconnected_error = 0;

    /* Private methods - DO NOT CALL */

    public function Tokenize($string, $separator = "")
    {
        if (!strcmp((string) $separator, "")) {
            $separator = $string;
            $string = $this->next_token;
        }
        for ($character = 0; $character < strlen((string) $separator); $character++) {
            if (GetType($position = strpos((string) $string, (string) $separator[$character])) === "integer") {
                $found = (isset($found) ? min($found, $position) : $position);
            }
        }
        if (isset($found)) {
            $this->next_token = substr((string) $string, $found + 1);
            return(substr((string) $string, 0, $found));
        } else {
            $this->next_token = "";
            return($string);
        }
    }

    public function OutputDebug($message)
    {
        $message .= "\n";
        if ($this->html_debug) {
            $message = str_replace("\n", "<br />\n", HtmlEntities($message));
        }
        echo $message;
        flush();
    }

    public function SetDataAccessError($error)
    {
        $this->error = $error;
        if (function_exists("socket_get_status")) {
            $status = socket_get_status($this->connection);
            if ($status["timed_out"]) {
                $this->error .= ": data access time out";
            } elseif ($status["eof"]) {
                $this->error .= ": the server disconnected";
                $this->disconnected_error = 1;
            }
        }
    }

    public function GetLine()
    {
        for ($line = "";;) {
            if (feof($this->connection)) {
                $this->error = "reached the end of data while reading from the SMTP server connection";
                return("");
            }
            if (
                GetType($data = @fgets($this->connection, 100)) !== "string"
                || strlen($data) == 0
            ) {
                $this->SetDataAccessError("it was not possible to read line from the SMTP server");
                return("");
            }
            $line .= $data;
            $length = strlen($line);
            if (
                $length >= 2
                && substr($line, $length - 2, 2) === "\r\n"
            ) {
                $line = substr($line, 0, $length - 2);
                if ($this->debug) {
                    $this->OutputDebug("S $line");
                }
                return($line);
            }
        }
    }

    public function PutLine($line): int
    {
        if ($this->debug) {
            $this->OutputDebug("C $line");
        }
        if (!@fwrite($this->connection, "$line\r\n")) {
            $this->SetDataAccessError("it was not possible to send a line to the SMTP server");
            return(0);
        }
        return(1);
    }

    public function PutData(&$data): int
    {
        if (strlen((string) $data)) {
            if ($this->debug) {
                $this->OutputDebug("C $data");
            }
            if (!@fwrite($this->connection, (string) $data)) {
                $this->SetDataAccessError("it was not possible to send data to the SMTP server");
                return(0);
            }
        }
        return(1);
    }

    public function VerifyResultLines($code, &$responses): int
    {
        $responses = [];
        $this->result_code = null;
        while (strlen((string) $line = $this->GetLine())) {
            if (isset($this->result_code)) {
                if (strcmp((string) $this->Tokenize($line, " -"), $this->result_code)) {
                    $this->error = $line;
                    return(0);
                }
            } else {
                $this->result_code = $this->Tokenize($line, " -");
                if (GetType($code) === "array") {
                    for ($codes = 0; $codes < count($code) && strcmp((string) $this->result_code, (string) $code[$codes]); $codes++);
                    if ($codes >= count($code)) {
                        $this->error = $line;
                        return(0);
                    }
                } else {
                    if (strcmp((string) $this->result_code, (string) $code)) {
                        $this->error = $line;
                        return(0);
                    }
                }
            }
            $responses[] = $this->Tokenize("");
            if (!strcmp((string) $this->result_code, (string) $this->Tokenize($line, " "))) {
                return(1);
            }
        }
        return(-1);
    }

    public function FlushRecipients(): int
    {
        if ($this->pending_sender) {
            if ($this->VerifyResultLines("250", $responses) <= 0) {
                return(0);
            }
            $this->pending_sender = 0;
        }
        for (; $this->pending_recipients; $this->pending_recipients--) {
            if ($this->VerifyResultLines(["250","251"], $responses) <= 0) {
                return(0);
            }
        }
        return(1);
    }

    public function ConnectToHost($domain, $port, $resolve_message): string
    {
        if ($this->ssl) {
            $version = explode(".", function_exists("phpversion") ? phpversion() : "3.0.7");
            $php_version = intval($version[0]) * 1000000 + intval($version[1]) * 1000 + intval($version[2]);
            if ($php_version < 4003000) {
                return("establishing SSL connections requires at least PHP version 4.3.0");
            }
            if (
                !function_exists("extension_loaded")
                || !extension_loaded("openssl")
            ) {
                return("establishing SSL connections requires the OpenSSL extension enabled");
            }
        }
        if (\OpenEMR\Common\Utils\ValidationUtils::isValidIpAddress((string) $domain, FILTER_FLAG_IPV4)) {
            $ip = $domain;
        } else {
            if ($this->debug) {
                $this->OutputDebug($resolve_message);
            }
            if (!strcmp($ip = @gethostbyname($domain), (string) $domain)) {
                return('could not resolve host "' . $domain . '"');
            }
        }
        if (
            strlen((string) $this->exclude_address)
            && !strcmp(@gethostbyname($this->exclude_address), (string) $ip)
        ) {
            return('domain "' . $domain . '" resolved to an address excluded to be valid');
        }
        if ($this->debug) {
            $this->OutputDebug('Connecting to host address "' . $ip . '" port ' . $port . "...");
        }
        if ($this->connection = ($this->timeout ? @fsockopen(($this->ssl ? "ssl://" : "") . $ip, $port, $errno, $error, $this->timeout) : @fsockopen(($this->ssl ? "ssl://" : "") . $ip, $port))) {
            return("");
        }
        $error = ($this->timeout ? strval($error) : "??");
        return match ($error) {
            "-3" => "-3 socket could not be created",
            "-4" => '-4 dns lookup on hostname "' . $domain . '" failed',
            "-5" => "-5 connection refused or timed out",
            "-6" => "-6 fdopen() call failed",
            "-7" => "-7 setvbuf() call failed",
            default => 'could not connect to the host "' . $domain . '": ' . $error,
        };
    }

    public function SASLAuthenticate($mechanisms, $credentials, &$authenticated, &$mechanism): int
    {
        $authenticated = 0;
        if (
            !function_exists("class_exists")
            || !class_exists("sasl_client_class")
        ) {
            $this->error = "it is not possible to authenticate using the specified mechanism because the SASL library class is not loaded";
            return(0);
        }
        $sasl = new sasl_client_class();
        $sasl->SetCredential("user", $credentials["user"]);
        $sasl->SetCredential("password", $credentials["password"]);
        if (isset($credentials["realm"])) {
            $sasl->SetCredential("realm", $credentials["realm"]);
        }
        if (isset($credentials["workstation"])) {
            $sasl->SetCredential("workstation", $credentials["workstation"]);
        }
        if (isset($credentials["mode"])) {
            $sasl->SetCredential("mode", $credentials["mode"]);
        }
        do {
            $status = $sasl->Start($mechanisms, $message, $interactions);
        } while ($status == SASL_INTERACT);
        switch ($status) {
            case SASL_CONTINUE:
                break;
            case SASL_NOMECH:
                if (strlen((string) $this->authentication_mechanism)) {
                    $this->error = "authenticated mechanism " . $this->authentication_mechanism . " may not be used: " . $sasl->error;
                    return(0);
                }
                break;
            default:
                $this->error = "Could not start the SASL authentication client: " . $sasl->error;
                return(0);
        }
        if (strlen((string) $mechanism = $sasl->mechanism)) {
            if ($this->PutLine("AUTH " . $sasl->mechanism . (isset($message) ? " " . base64_encode($message) : "")) == 0) {
                $this->error = "Could not send the AUTH command";
                return(0);
            }
            if (!$this->VerifyResultLines(["235","334"], $responses)) {
                return(0);
            }
            switch ($this->result_code) {
                case "235":
                    $response = "";
                    $authenticated = 1;
                    break;
                case "334":
                    $response = \OpenEMR\Common\Utils\LenientBase64::decode((string) $responses[0]);
                    break;
                default:
                    $this->error = "Authentication error: " . $responses[0];
                    return(0);
            }
            for (; !$authenticated;) {
                do {
                    $status = $sasl->Step($response, $message, $interactions);
                } while ($status == SASL_INTERACT);
                switch ($status) {
                    case SASL_CONTINUE:
                        if ($this->PutLine(base64_encode((string) $message)) == 0) {
                            $this->error = "Could not send the authentication step message";
                            return(0);
                        }
                        if (!$this->VerifyResultLines(["235","334"], $responses)) {
                            return(0);
                        }
                        switch ($this->result_code) {
                            case "235":
                                $response = "";
                                $authenticated = 1;
                                break;
                            case "334":
                                $response = \OpenEMR\Common\Utils\LenientBase64::decode((string) $responses[0]);
                                break;
                            default:
                                $this->error = "Authentication error: " . $responses[0];
                                return(0);
                        }
                        break;
                    default:
                        $this->error = "Could not process the SASL authentication step: " . $sasl->error;
                        return(0);
                }
            }
        }
        return(1);
    }

    /* Public methods */

    public function Connect($domain = ""): int
    {
        if (strcmp((string) $this->state, "Disconnected")) {
            $this->error = "connection is already established";
            return(0);
        }
        $this->disconnected_error = 0;
        $this->error = "";
        $error = "";
        $this->esmtp_host = "";
        $this->esmtp_extensions = [];
        $hosts = [];
        if ($this->direct_delivery) {
            if (strlen((string) $domain) == 0) {
                return(1);
            }
            $hosts = [];
            $weights = [];
            $mxhosts = [];
            $getmxrr = $this->getmxrr;
            if (
                function_exists($getmxrr)
                && $getmxrr($domain, $hosts, $weights)
            ) {
                for ($host = 0; $host < count($hosts); $host++) {
                    $mxhosts[$weights[$host]] = $hosts[$host];
                }
                KSort($mxhosts);
                for (Reset($mxhosts),$host = 0; $host < count($mxhosts); Next($mxhosts),$host++) {
                    $hosts[$host] = $mxhosts[Key($mxhosts)];
                }
            } else {
                if (strcmp(@gethostbyname($domain), (string) $domain) != 0) {
                    $hosts[] = $domain;
                }
            }
        } else {
            if (strlen((string) $this->host_name)) {
                $hosts[] = $this->host_name;
            }
            if (strlen((string) $this->pop3_auth_host)) {
                $user = $this->user;
                if (strlen((string) $user) == 0) {
                    $this->error = "it was not specified the POP3 authentication user";
                    return(0);
                }
                $password = $this->password;
                if (strlen((string) $password) == 0) {
                    $this->error = "it was not specified the POP3 authentication password";
                    return(0);
                }
                $domain = $this->pop3_auth_host;
                $this->error = $this->ConnectToHost($domain, $this->pop3_auth_port, 'Resolving POP3 authentication host "' . $domain . '"...');
                if (strlen((string) $this->error)) {
                    return(0);
                }
                if (strlen((string) $response = $this->GetLine()) == 0) {
                    return(0);
                }
                if (strcmp((string) $this->Tokenize($response, " "), "+OK")) {
                    $this->error = "POP3 authentication server greeting was not found";
                    return(0);
                }
                if (
                    !$this->PutLine("USER " . $this->user)
                    || strlen((string) $response = $this->GetLine()) == 0
                ) {
                    return(0);
                }
                if (strcmp((string) $this->Tokenize($response, " "), "+OK")) {
                    $this->error = "POP3 authentication user was not accepted: " . $this->Tokenize("\r\n");
                    return(0);
                }
                if (
                    !$this->PutLine("PASS " . $password)
                    || strlen((string) $response = $this->GetLine()) == 0
                ) {
                    return(0);
                }
                if (strcmp((string) $this->Tokenize($response, " "), "+OK")) {
                    $this->error = "POP3 authentication password was not accepted: " . $this->Tokenize("\r\n");
                    return(0);
                }
                fclose($this->connection);
                $this->connection = 0;
            }
        }
        if (count($hosts) == 0) {
            $this->error = "could not determine the SMTP to connect";
            return(0);
        }
        for ($host = 0, $error = "not connected"; strlen($error) && $host < count($hosts); $host++) {
            $domain = $hosts[$host];
            $error = $this->ConnectToHost($domain, $this->host_port, "Resolving SMTP server domain \"$domain\"...");
        }
        if (strlen($error)) {
            $this->error = $error;
            return(0);
        }
        $timeout = ($this->data_timeout ?: $this->timeout);
        if (
            $timeout
            && function_exists("socket_set_timeout")
        ) {
            socket_set_timeout($this->connection, $timeout, 0);
        }
        if ($this->debug) {
            $this->OutputDebug('Connected to SMTP server "' . $domain . '".');
        }
        if (
            !strcmp((string) $localhost = $this->localhost, "")
            && !strcmp($localhost = getenv("SERVER_NAME"), "")
            && !strcmp($localhost = getenv("HOST"), "")
        ) {
            $localhost = "localhost";
        }
        $success = 0;
        if ($this->VerifyResultLines("220", $responses) > 0) {
            $fallback = 1;
            if (
                $this->esmtp
                || strlen((string) $this->user)
            ) {
                if ($this->PutLine("EHLO $localhost")) {
                    if (($success_code = $this->VerifyResultLines("250", $responses)) > 0) {
                        $this->esmtp_host = $this->Tokenize($responses[0], " ");
                        for ($response = 1; $response < count($responses); $response++) {
                            $extension = strtoupper((string) $this->Tokenize($responses[$response], " "));
                            $this->esmtp_extensions[$extension] = $this->Tokenize("");
                        }
                        $success = 1;
                        $fallback = 0;
                    } else {
                        if ($success_code == 0) {
                            $code = $this->Tokenize($this->error, " -");
                            if ($code == "421") {
                                $fallback = 0;
                            }
                        }
                    }
                } else {
                    $fallback = 0;
                }
            }
            if ($fallback) {
                if (
                    $this->PutLine("HELO $localhost")
                    && $this->VerifyResultLines("250", $responses) > 0
                ) {
                    $success = 1;
                }
            }
            if (
                $success
                && strlen((string) $this->user)
                && strlen((string) $this->pop3_auth_host) == 0
            ) {
                if (!isset($this->esmtp_extensions["AUTH"])) {
                    $this->error = "server does not require authentication";
                    $success = 0;
                } else {
                    if (strlen((string) $this->authentication_mechanism)) {
                        $mechanisms = [$this->authentication_mechanism];
                    } else {
                        $mechanisms = [];
                        for ($authentication = $this->Tokenize($this->esmtp_extensions["AUTH"], " "); strlen((string) $authentication); $authentication = $this->Tokenize(" ")) {
                            $mechanisms[] = $authentication;
                        }
                    }
                    $credentials = [
                        "user" => $this->user,
                        "password" => $this->password
                    ];
                    if (strlen((string) $this->realm)) {
                        $credentials["realm"] = $this->realm;
                    }
                    if (strlen((string) $this->workstation)) {
                        $credentials["workstation"] = $this->workstation;
                    }
                    $success = $this->SASLAuthenticate($mechanisms, $credentials, $authenticated, $mechanism);
                    if (
                        !$success
                        && !strcmp((string) $mechanism, "PLAIN")
                    ) {
                        /*
                         * Author:  Russell Robinson, 25 May 2003, http://www.tectite.com/
                         * Purpose: Try various AUTH PLAIN authentication methods.
                         */
                        $mechanisms = ["PLAIN"];
                        $credentials = [
                            "user" => $this->user,
                            "password" => $this->password
                        ];
                        if (strlen((string) $this->realm)) {
                            /*
                             * According to: http://www.sendmail.org/~ca/email/authrealms.html#authpwcheck_method
                             * some sendmails won't accept the realm, so try again without it
                             */
                            $success = $this->SASLAuthenticate($mechanisms, $credentials, $authenticated, $mechanism);
                        }
                        if (!$success) {
                            /*
                             * It was seen an EXIM configuration like this:
                             * user^password^unused
                             */
                            $credentials["mode"] = SASL_PLAIN_EXIM_DOCUMENTATION_MODE;
                            $success = $this->SASLAuthenticate($mechanisms, $credentials, $authenticated, $mechanism);
                        }
                        if (!$success) {
                            /*
                             * ... though: http://exim.work.de/exim-html-3.20/doc/html/spec_36.html
                             * specifies: ^user^password
                             */
                            $credentials["mode"] = SASL_PLAIN_EXIM_MODE;
                            $success = $this->SASLAuthenticate($mechanisms, $credentials, $authenticated, $mechanism);
                        }
                    }
                    if (
                        $success
                        && strlen((string) $mechanism) == 0
                    ) {
                        $this->error = "it is not supported any of the authentication mechanisms required by the server";
                        $success = 0;
                    }
                }
            }
        }
        if ($success) {
            $this->state = "Connected";
            $this->connected_domain = $domain;
        } else {
            fclose($this->connection);
            $this->connection = 0;
        }
        return($success);
    }

    public function MailFrom($sender): int
    {
        if ($this->direct_delivery) {
            switch ($this->state) {
                case "Disconnected":
                    $this->direct_sender = $sender;
                    return(1);
                case "Connected":
                    $sender = $this->direct_sender;
                    break;
                default:
                    $this->error = "direct delivery connection is already established and sender is already set";
                    return(0);
            }
        } else {
            if (strcmp((string) $this->state, "Connected")) {
                $this->error = "connection is not in the initial state";
                return(0);
            }
        }
        $this->error = "";
        if (!$this->PutLine("MAIL FROM:<$sender>")) {
            return(0);
        }
        if (
            !isset($this->esmtp_extensions["PIPELINING"])
            && $this->VerifyResultLines("250", $responses) <= 0
        ) {
            return(0);
        }
        $this->state = "SenderSet";
        if (isset($this->esmtp_extensions["PIPELINING"])) {
            $this->pending_sender = 1;
        }
        $this->pending_recipients = 0;
        return(1);
    }

    public function SetRecipient($recipient)
    {
        if ($this->direct_delivery) {
            if (GetType($at = strrpos((string) $recipient, "@")) !== "integer") {
                return("it was not specified a valid direct recipient");
            }
            $domain = substr((string) $recipient, $at + 1);
            switch ($this->state) {
                case "Disconnected":
                    if (!$this->Connect($domain)) {
                        return(0);
                    }
                    if (!$this->MailFrom("")) {
                        $error = $this->error;
                        $this->Disconnect();
                        $this->error = $error;
                        return(0);
                    }
                    break;
                case "SenderSet":
                case "RecipientSet":
                    if (strcmp((string) $this->connected_domain, $domain)) {
                        $this->error = "it is not possible to deliver directly to recipients of different domains";
                        return(0);
                    }
                    break;
                default:
                    $this->error = "connection is already established and the recipient is already set";
                    return(0);
            }
        } else {
            switch ($this->state) {
                case "SenderSet":
                case "RecipientSet":
                    break;
                default:
                    $this->error = "connection is not in the recipient setting state";
                    return(0);
            }
        }
        $this->error = "";
        if (!$this->PutLine("RCPT TO:<$recipient>")) {
            return(0);
        }
        if (isset($this->esmtp_extensions["PIPELINING"])) {
            $this->pending_recipients++;
            if ($this->pending_recipients >= $this->maximum_piped_recipients) {
                if (!$this->FlushRecipients()) {
                    return(0);
                }
            }
        } else {
            if ($this->VerifyResultLines(["250","251"], $responses) <= 0) {
                return(0);
            }
        }
        $this->state = "RecipientSet";
        return(1);
    }

    public function StartData(): int
    {
        if (strcmp((string) $this->state, "RecipientSet")) {
            $this->error = "connection is not in the start sending data state";
            return(0);
        }
        $this->error = "";
        if (!$this->PutLine("DATA")) {
            return(0);
        }
        if ($this->pending_recipients) {
            if (!$this->FlushRecipients()) {
                return(0);
            }
        }
        if ($this->VerifyResultLines("354", $responses) <= 0) {
            return(0);
        }
        $this->state = "SendingData";
        return(1);
    }

    public function PrepareData(&$data, &$output, $preg = 1)
    {
        if (
            $preg
            && function_exists("preg_replace")
        ) {
            $output = preg_replace(["/\n\n|\r\r/","/(^|[^\r])\n/","/\r([^\n]|\$)/D","/(^|\n)\\./"], ["\r\n\r\n","\\1\r\n","\r\n\\1","\\1.."], (string) $data);
        } else {
            $output = preg_replace("#(^|\n)\\.#m", "\\1..", (string) preg_replace("#\r([^\n]|\$)#m", "\r\n\\1", (string) preg_replace("#(^|[^\r])\n#m", "\\1\r\n", (string) preg_replace("#\n\n|\r\r#m", "\r\n\r\n", (string) $data))));
        }
    }

    public function SendData($data): int
    {
        if (strcmp((string) $this->state, "SendingData")) {
            $this->error = "connection is not in the sending data state";
            return(0);
        }
        $this->error = "";
        return($this->PutData($data));
    }

    public function EndSendingData(): int
    {
        if (strcmp((string) $this->state, "SendingData")) {
            $this->error = "connection is not in the sending data state";
            return(0);
        }
        $this->error = "";
        if (
            !$this->PutLine("\r\n.")
            || $this->VerifyResultLines("250", $responses) <= 0
        ) {
            return(0);
        }
        $this->state = "Connected";
        return(1);
    }

    public function ResetConnection(): int
    {
        switch ($this->state) {
            case "Connected":
                return(1);
            case "SendingData":
                $this->error = "can not reset the connection while sending data";
                return(0);
            case "Disconnected":
                $this->error = "can not reset the connection before it is established";
                return(0);
        }
        $this->error = "";
        if (
            !$this->PutLine("RSET")
            || $this->VerifyResultLines("250", $responses) <= 0
        ) {
            return(0);
        }
        $this->state = "Connected";
        return(1);
    }

    public function Disconnect($quit = 1): int
    {
        if (!strcmp((string) $this->state, "Disconnected")) {
            $this->error = "it was not previously established a SMTP connection";
            return(0);
        }
        $this->error = "";
        if (
            !strcmp((string) $this->state, "Connected")
            && $quit
            && (!$this->PutLine("QUIT")
            || ($this->VerifyResultLines("221", $responses) <= 0
            && !$this->disconnected_error))
        ) {
            return(0);
        }
        if ($this->disconnected_error) {
            $this->disconnected_error = 0;
        } else {
            fclose($this->connection);
        }
        $this->connection = 0;
        $this->state = "Disconnected";
        if ($this->debug) {
            $this->OutputDebug("Disconnected.");
        }
        return(1);
    }

    public function SendMessage($sender, $recipients, $headers, $body)
    {
        if (($success = $this->Connect())) {
            if (($success = $this->MailFrom($sender))) {
                for ($recipient = 0; $recipient < count($recipients); $recipient++) {
                    if (!($success = $this->SetRecipient($recipients[$recipient]))) {
                        break;
                    }
                }
                if (
                    $success
                    && ($success = $this->StartData())
                ) {
                    for ($header_data = "",$header = 0; $header < count($headers); $header++) {
                        $header_data .= $headers[$header] . "\r\n";
                    }
                    if (($success = $this->SendData($header_data . "\r\n"))) {
                        $this->PrepareData($body, $body_data);
                        $success = $this->SendData($body_data);
                    }
                    if ($success) {
                        $success = $this->EndSendingData();
                    }
                }
            }
            $error = $this->error;
            $disconnect_success = $this->Disconnect($success);
            if ($success) {
                $success = $disconnect_success;
            } else {
                $this->error = $error;
            }
        }
        return($success);
    }
}

// Emit last: in error mode it throws, and the classes must already exist.
\OpenEMR\BC\Deprecation::emit('library/classes/smtp/smtp.php is deprecated; use MyMailer, or phpmailer/phpmailer directly.');
