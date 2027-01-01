<?php

/*
 * sasl.php
 *
 * @(#) $Id$
 *
 */

// phpcs:disable PSR1.Classes.ClassDeclaration.MissingNamespace,PSR1.Classes.ClassDeclaration.MultipleClasses,Squiz.Classes.ValidClassName.NotPascalCase -- bundled SASL classes, removed by #16801

define("SASL_INTERACT", 2);
define("SASL_CONTINUE", 1);
define("SASL_OK", 0);
define("SASL_FAIL", -1);
define("SASL_NOMECH", -4);

/**
 * @deprecated since 8.7.0; use MyMailer, or phpmailer/phpmailer directly.
 *             Nothing in OpenEMR calls it. Scheduled for removal no earlier than 8.8.0.
 */
class sasl_interact_class
{
    public $id;
    public $challenge;
    public $prompt;
    public $default_result;
    public $result;
}

/*
{metadocument}<?xml version="1.0" encoding="UTF-8" ?>
<class>

    <package>net.manuellemos.sasl</package>

    <version>@(#) $Id$</version>
    <copyright>Copyright © (C) Manuel Lemos 2004</copyright>
    <title>Simple Authentication and Security Layer client</title>
    <author>Manuel Lemos</author>
    <authoraddress>mlemos-at-acm.org</authoraddress>

    <documentation>
        <idiom>en</idiom>
        <purpose>Provide a common interface to plug-in driver classes that
            implement different mechanisms for authentication used by clients of
            standard protocols like SMTP, POP3, IMAP, HTTP, etc.. Currently the
            supported authentication mechanisms are: <tt>PLAIN</tt>,
            <tt>LOGIN</tt>, <tt>CRAM-MD5</tt>, <tt>Digest</tt> and <tt>NTML</tt>
            (Windows or Samba).</purpose>
        <usage>.</usage>
    </documentation>

{/metadocument}
*/

/**
 * @deprecated since 8.7.0; use MyMailer, or phpmailer/phpmailer directly.
 *             Nothing in OpenEMR calls it. Scheduled for removal no earlier than 8.8.0.
 */
class sasl_client_class
{
    /* Public variables */

/*
{metadocument}
    <variable>
        <name>error</name>
        <type>STRING</type>
        <value></value>
        <documentation>
            <purpose>Store the message that is returned when an error
                occurs.</purpose>
            <usage>Check this variable to understand what happened when a call to
                any of the class functions has failed.<paragraphbreak />
                This class uses cumulative error handling. This means that if one
                class functions that may fail is called and this variable was
                already set to an error message due to a failure in a previous call
                to the same or other function, the function will also fail and does
                not do anything.<paragraphbreak />
                This allows programs using this class to safely call several
                functions that may fail and only check the failure condition after
                the last function call.<paragraphbreak />
                Just set this variable to an empty string to clear the error
                condition.</usage>
        </documentation>
    </variable>
{/metadocument}
*/
    public $error = '';

/*
{metadocument}
    <variable>
        <name>mechanism</name>
        <type>STRING</type>
        <value></value>
        <documentation>
            <purpose>Store the name of the mechanism that was selected during the
                call to the <functionlink>Start</functionlink> function.</purpose>
            <usage>You can access this variable but do not change it.</usage>
        </documentation>
    </variable>
{/metadocument}
*/
    public $mechanism = '';

/*
{metadocument}
    <variable>
        <name>encode_response</name>
        <type>BOOLEAN</type>
        <value>1</value>
        <documentation>
            <purpose>Let the drivers inform the applications whether responses
                need to be encoded.</purpose>
            <usage>Applications should check this variable before sending
                authentication responses to the server to determine if the
                responses need to be encoded, eventually with base64 algorithm.</usage>
        </documentation>
    </variable>
{/metadocument}
*/
    public $encode_response = 1;

    /* Private variables */

    public $driver;
    public $drivers = [
        "Digest"   => ["digest_sasl_client_class",   "digest_sasl_client.php"   ],
        "CRAM-MD5" => ["cram_md5_sasl_client_class", "cram_md5_sasl_client.php" ],
        "LOGIN"    => ["login_sasl_client_class",    "login_sasl_client.php"    ],
        "NTLM"     => ["ntlm_sasl_client_class",     "ntlm_sasl_client.php"     ],
        "PLAIN"    => ["plain_sasl_client_class",    "plain_sasl_client.php"    ],
        "Basic"    => ["basic_sasl_client_class",    "basic_sasl_client.php"    ]
    ];
    public $credentials = [];

    /* Public functions */

/*
{metadocument}
    <function>
        <name>SetCredential</name>
        <type>VOID</type>
        <documentation>
            <purpose>Store the value of a credential that may be used by any of
             the supported mechanisms to process the authentication messages and
             responses.</purpose>
            <usage>Call this function before starting the authentication dialog
                to pass all the credential values that be needed to use the type
                of authentication that the applications may need.</usage>
            <returnvalue>.</returnvalue>
        </documentation>
        <argument>
            <name>key</name>
            <type>STRING</type>
            <documentation>
                <purpose>Specify the name of the credential key.</purpose>
            </documentation>
        </argument>
        <argument>
            <name>value</name>
            <type>STRING</type>
            <documentation>
                <purpose>Specify the value for the credential.</purpose>
            </documentation>
        </argument>
        <do>
{/metadocument}
*/
    public function SetCredential($key, $value)
    {
        $this->credentials[$key] = $value;
    }
/*
{metadocument}
        </do>
    </function>
{/metadocument}
*/

/*
{metadocument}
    <function>
        <name>GetCredentials</name>
        <type>INTEGER</type>
        <documentation>
            <purpose>Retrieve the values of one or more credentials to be used by
                the authentication mechanism classes.</purpose>
            <usage>This is meant to be used by authentication mechanism driver
                classes to retrieve the credentials that may be needed.</usage>
            <returnvalue>The function may return <tt>SASL_CONTINUE</tt> if it
                succeeded, or <tt>SASL_NOMECH</tt> if it was not possible to
                retrieve one of the requested credentials.</returnvalue>
        </documentation>
        <argument>
            <name>credentials</name>
            <type>HASH</type>
            <documentation>
                <purpose>Reference to an associative array variable with all the
                    credentials that are being requested. The function initializes
                    this associative array values.</purpose>
            </documentation>
        </argument>
        <argument>
            <name>defaults</name>
            <type>HASH</type>
            <documentation>
                <purpose>Associative arrays with default values for credentials
                    that may have not been defined.</purpose>
            </documentation>
        </argument>
        <argument>
            <name>interactions</name>
            <type>ARRAY</type>
            <documentation>
                <purpose>Not yet in use. It is meant to provide context
                    information to retrieve credentials that may be obtained
                    interacting with the user.</purpose>
            </documentation>
        </argument>
        <do>
{/metadocument}
*/
    public function GetCredentials(&$credentials, $defaults, &$interactions): int
    {
        Reset($credentials);
        $end = (GetType($key = Key($credentials)) !== "string");
        for (; !$end;) {
            if (!isset($this->credentials[$key])) {
                if (isset($defaults[$key])) {
                    $credentials[$key] = $defaults[$key];
                } else {
                    $this->error = "the requested credential " . $key . " is not defined";
                    return(SASL_NOMECH);
                }
            } else {
                $credentials[$key] = $this->credentials[$key];
            }
            Next($credentials);
            $end = (GetType($key = Key($credentials)) !== "string");
        }
        return(SASL_CONTINUE);
    }
/*
{metadocument}
        </do>
    </function>
{/metadocument}
*/

/*
{metadocument}
    <function>
        <name>Start</name>
        <type>INTEGER</type>
        <documentation>
            <purpose>Process the initial authentication step initializing the
                driver class that implements the first of the list of requested
                mechanisms that is supported by this SASL client library
                implementation.</purpose>
            <usage>Call this function specifying a list of mechanisms that the
                server supports. If the <argumentlink>
                    <argument>message</argument>
                    <function>Start</function>
                </argumentlink> argument returns a string, it should be sent to
                the server as initial message. Check the
                <variablelink>encode_response</variablelink> variable to determine
                whether the initial message needs to be encoded, eventually with
                base64 algorithm, before it is sent to the server.</usage>
            <returnvalue>The function may return <tt>SASL_CONTINUE</tt> if it
                could start one of the requested authentication mechanisms. It
                may return <tt>SASL_NOMECH</tt> if it was not possible to start
                any of the requested mechanisms. It returns <tt>SASL_FAIL</tt> or
                other value in case of error.</returnvalue>
        </documentation>
        <argument>
            <name>mechanisms</name>
            <type>ARRAY</type>
            <inout />
            <documentation>
                <purpose>Define the list of names of authentication mechanisms
                    supported by the that should be tried.</purpose>
            </documentation>
        </argument>
        <argument>
            <name>message</name>
            <type>STRING</type>
            <out />
            <documentation>
                <purpose>Return the initial message that should be sent to the
                    server to start the authentication dialog. If this value is
                    undefined, no message should be sent to the server.</purpose>
            </documentation>
        </argument>
        <argument>
            <name>interactions</name>
            <type>ARRAY</type>
            <documentation>
                <purpose>Not yet in use. It is meant to provide context
                    information to interact with the end user.</purpose>
            </documentation>
        </argument>
        <do>
{/metadocument}
*/
    public function Start($mechanisms, &$message, &$interactions)
    {
        if (strlen((string) $this->error)) {
            return(SASL_FAIL);
        }
        if (isset($this->driver)) {
            return($this->driver->Start($this, $message, $interactions));
        }
        $no_mechanism_error = "";
        for ($m = 0; $m < count($mechanisms); $m++) {
            $mechanism = $mechanisms[$m];
            if (isset($this->drivers[$mechanism])) {
                if (!class_exists($this->drivers[$mechanism][0])) {
                    require(__DIR__ . "/" . $this->drivers[$mechanism][1]);
                }
                $this->driver = new $this->drivers[$mechanism][0]();
                if ($this->driver->Initialize($this)) {
                    $this->encode_response = 1;
                    $status = $this->driver->Start($this, $message, $interactions);
                    switch ($status) {
                        case SASL_NOMECH:
                            $this->driver = null;
                            if (strlen((string) $no_mechanism_error) == 0) {
                                $no_mechanism_error = $this->error;
                            }
                            $this->error = "";
                            break;
                        case SASL_CONTINUE:
                            $this->mechanism = $mechanism;
                            return($status);
                        default:
                            $this->driver = null;
                            $this->error = "";
                            return($status);
                    }
                } else {
                    $this->driver = null;
                    if (strlen((string) $no_mechanism_error) == 0) {
                        $no_mechanism_error = $this->error;
                    }
                    $this->error = "";
                }
            }
        }
        $this->error = (strlen((string) $no_mechanism_error) ? $no_mechanism_error : "it was not requested any of the authentication mechanisms that are supported");
        return(SASL_NOMECH);
    }
/*
{metadocument}
        </do>
    </function>
{/metadocument}
*/

/*
{metadocument}
    <function>
        <name>Step</name>
        <type>INTEGER</type>
        <documentation>
            <purpose>Process the authentication steps after the initial step,
                until the authentication iteration dialog is complete.</purpose>
            <usage>Call this function iteratively after a successful initial
                step calling the <functionlink>Start</functionlink> function.</usage>
            <returnvalue>The function returns <tt>SASL_CONTINUE</tt> if step was
                processed successfully, or returns <tt>SASL_FAIL</tt> in case of
                error.</returnvalue>
        </documentation>
        <argument>
            <name>response</name>
            <type>STRING</type>
            <in />
            <documentation>
                <purpose>Pass the response returned by the server to the previous
                    step.</purpose>
            </documentation>
        </argument>
        <argument>
            <name>message</name>
            <type>STRING</type>
            <out />
            <documentation>
                <purpose>Return the message that should be sent to the server to
                    continue the authentication dialog. If this value is undefined,
                    no message should be sent to the server.</purpose>
            </documentation>
        </argument>
        <argument>
            <name>interactions</name>
            <type>ARRAY</type>
            <documentation>
                <purpose>Not yet in use. It is meant to provide context
                    information to interact with the end user.</purpose>
            </documentation>
        </argument>
        <do>
{/metadocument}
*/
    public function Step($response, &$message, &$interactions)
    {
        if (strlen((string) $this->error)) {
            return(SASL_FAIL);
        }
        return($this->driver->Step($this, $response, $message, $interactions));
    }
/*
{metadocument}
        </do>
    </function>
{/metadocument}
*/
}

/*

{metadocument}
</class>
{/metadocument}

*/

// Emit last: in error mode it throws, and the classes must already exist.
\OpenEMR\BC\Deprecation::emit('library/classes/smtp/sasl.php is deprecated; use MyMailer, or phpmailer/phpmailer directly.');
