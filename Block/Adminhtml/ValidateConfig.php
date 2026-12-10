<?php
/**
 * Copyright © MagePal LLC. All rights reserved.
 * See COPYING.txt for license details.
 * https://www.magepal.com | support@magepal.com
 */

namespace MagePal\GmailSmtpApp\Block\Adminhtml;

use Exception;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Validator\EmailAddress;
use Magento\Store\Model\ScopeInterface;
use MagePal\GmailSmtpApp\Helper\Data;
use MagePal\GmailSmtpApp\Model\Email;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\Auth\LoginAuthenticator;
use Symfony\Component\Mailer\Transport\Smtp\Auth\PlainAuthenticator;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface as SymfonyTransportInterface;
use Symfony\Component\Mime\Email as SymfonyEmail;
use Symfony\Component\Mime\Address;

class ValidateConfig extends Template
{
    /**
     * @var Data
     */
    protected $_dataHelper;

    /**
     * @var Email
     */
    protected $_email;

    /**
     * @var string
     */
    protected $toAddress;

    /**
     * @var string
     */
    protected $fromAddress;

    /**
     * @var string
     */
    protected $storeId = null;

    private $scopeType = ScopeInterface::SCOPE_STORE;

    private $scopeCode = null;

    /**
     * Remove values from global post and store values locally
     * @var array()
     */
    protected $configFields = [
        'active' => '',
        'name' => '',
        'auth' => '',
        'ssl' => '',
        'smtphost' => '',
        'smtpport' => '',
        'username' => '',
        'password' => '',
        'set_reply_to' => '',
        'set_from' => '',
        'set_return_path' => '',
        'return_path_email' => '',
        'custom_from_email' => '',
        'email' => '',
        'from_email' => ''
    ];

    /**
     * @var EmailAddress
     */
    protected $emailAddressValidator;

    /**
     * EmailTest constructor.
     * @param Context $context
     * @param Data $dataHelper
     * @param Email $email
     * @param EmailAddress $emailAddressValidator
     * @param array $data
     */
    public function __construct(
        Context $context,
        Data $dataHelper,
        Email $email,
        EmailAddress $emailAddressValidator,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->_dataHelper = $dataHelper;
        $this->_email = $email;
        $this->emailAddressValidator = $emailAddressValidator;

        $this->init();
    }

    /**
     * @param $id
     * @return $this
     */
    public function setStoreId($id)
    {
        $this->storeId = $id;
        return $this;
    }

    /**
     * @return string|null
     */
    public function getStoreId()
    {
        return $this->storeId;
    }

    /**
     * @return string
     */
    public function getScopeType()
    {
        return $this->scopeType;
    }

    /**
     * @return null
     */
    public function getScopeCode()
    {
        return $this->scopeCode;
    }

    /**
     * @param null $key
     * @return array|mixed|string
     */
    public function getConfig($key = null)
    {
        if ($key === null) {
            return $this->configFields;
        }

        return array_key_exists($key, $this->configFields) ? $this->configFields[$key] : '';
    }

    /**
     * @param string $key
     * @param string $value
     * @return array|mixed|string
     */
    public function setConfig($key, $value = null)
    {
        if ($key !== null && array_key_exists($key, $this->configFields)) {
            $this->configFields[$key] = $value;
        }

        return $this;
    }

    /**
     * Load default config if config is lock using "bin/magento config:set"
     */
    public function loadDefaultConfig()
    {
        $request = $this->getRequest();

        if ($request->getParam('website', false)) {
            $this->scopeCode = $request->getParam('website');
            $this->scopeType = ScopeInterface::SCOPE_WEBSITE;
        } elseif ($request->getParam('store', false)) {
            $this->scopeCode = $request->getParam('store');
            $this->scopeType = ScopeInterface::SCOPE_STORE;
        } else {
            $this->scopeCode = null;
            $this->scopeType = ScopeInterface::SCOPE_STORE;
        }

        $formPostArray = (array) $request->getPost();

        $fields = array_keys($this->configFields);
        foreach ($fields as $field) {
            if (!array_key_exists($field, $formPostArray)) {
                $this->setConfig($field, $this->_dataHelper->getConfigValue($field, $this->getScopeType(), $this->getScopeCode()));
            } else {
                $this->setConfig($field, $request->getPost($field));
            }
        }

        return $this;
    }

    /**
     * @return void
     */
    protected function init()
    {
        $this->loadDefaultConfig();

        $this->toAddress = $this->getConfig('email') ? filter_var($this->getConfig('email'), FILTER_VALIDATE_EMAIL) : $this->getConfig('username');

        $this->fromAddress = trim((string) $this->getConfig('from_email'));

        if (!$this->emailAddressValidator->isValid($this->fromAddress)) {
            $this->fromAddress = $this->toAddress;
        }
    }

    /**
     * @return array
     */
    public function verify()
    {
        $settings = [
            'server_email' => 'validateServerEmailSetting',
            'magento_email_setting' => 'validateMagentoEmailStatus',
            'module_email_setting' => 'validateModuleEmailStatus',
            'magento_email' => 'validateMagentoEmailSetting'
        ];

        $hasError = false;

        foreach ($settings as $functionName) {
            $result = $this->$functionName();

            if (array_key_exists('has_error', $result)) {
                if ($result['has_error'] === true) {
                    $hasError = true;
                    break;
                }
            } else {
                $hasError = true;
                $result = $this->error(true, 'MP103 - Unknown Error');
                break;
            }
        }

        if (!$hasError) {
            $result['msg'] = __(
                'Please check your email %1 and flush your Magento cache',
                $this->toAddress
            );
        }

        return [$result];
    }

    /**
     * @return array
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     */
    protected function validateServerEmailSetting()
    {
        $request = $this->getRequest();

        $username = $this->getConfig('username');
        $postedPassword = $request->getPost('password');

        if ($postedPassword === '******') {
            $scopeType = $this->getScopeType();
            $scopeCode = $this->getScopeCode();
            $connectionMatches = (string) $this->getConfig('smtphost')
                    === (string) $this->_dataHelper->getConfigSmtpHost($scopeType, $scopeCode)
                && (string) $this->getConfig('smtpport')
                    === (string) $this->_dataHelper->getConfigSmtpPort($scopeType, $scopeCode)
                && (string) $username
                    === (string) $this->_dataHelper->getConfigUsername($scopeType, $scopeCode);

            if (!$connectionMatches) {
                $this->_logger->warning(
                    'Potential SMTP credential disclosure attempt blocked: submitted connection settings '
                    . 'do not match the saved settings.'
                );
                return $this->error(true, __('Please reenter your password'));
            }

            $password = $this->_dataHelper->getConfigPassword($scopeType, $scopeCode);
        } elseif (is_string($postedPassword) && $postedPassword !== '') {
            $password = $postedPassword;
        } else {
            return $this->error(
                true,
                __('Please reenter your password')
            );
        }
        $this->setConfig('password', $password);

        $auth = strtolower($this->getConfig('auth'));

        //if default view
        //see https://github.com/magento/magento2/issues/3019
        if (!$request->getParam('store', false)) {
            if ($auth != 'none' && (empty($username) || empty($password))) {
                return $this->error(
                    true,
                    __('Please enter a valid username/password')
                );
            }
        }

        $name = 'Test from MagePal SMTP';
        $from = trim((string) $this->getConfig('from_email'));
        $from = filter_var($from, FILTER_VALIDATE_EMAIL) ? $from : $username;
        $this->fromAddress = filter_var($username, FILTER_VALIDATE_EMAIL) ? $username : $from;
        $htmlBody = $this->_email->getEmailBody();

        $message = new SymfonyEmail();
        $message->to(new Address($this->toAddress, 'MagePal SMTP'))
            ->from(new Address($this->fromAddress, $name))
            ->subject('Hello from MagePal SMTP (1 of 2)')
            ->html($htmlBody);

        $result = $this->error();

        try {
            $transport = $this->getMailTransportSmtp();
            $transport->send($message);
        } catch (\InvalidArgumentException | TransportException $e) {
            $result = $this->error(true, __($e->getMessage()));
        } catch (Exception $e) {
            $this->_logger->critical($e);
            $result = $this->error(
                true,
                __('Unable to send test email. Please check your SMTP configuration and try again.')
            );
        }

        return $result;
    }

    public function getMailTransportSmtp()
    {
        $username = $this->getConfig('username');
        $password = $this->getConfig('password');
        $auth = strtolower($this->getConfig('auth'));
        $name = $this->getConfig('name');
        $host = $this->getConfig('smtphost');
        $port = $this->getConfig('smtpport');
        $ssl = $this->getConfig('ssl');

        // Validate SMTP host is not a private/reserved IP
        if (!$this->_dataHelper->isSafeSmtpHost($host)) {
            throw new \InvalidArgumentException(
                'Invalid SMTP host: private and reserved IP addresses are not allowed.'
            );
        }

        // Validate port is in valid range
        if (!$this->_dataHelper->isValidSmtpPort($port)) {
            throw new \InvalidArgumentException('Invalid SMTP port: must be between 1 and 65535.');
        }

        // Enforce TLS for all connections, not just authenticated ones
        $tls = ($ssl !== 'starttls');

        /** @var SymfonyTransportInterface $transport */
        $transport = new EsmtpTransport($host, $port, $tls);

        if ($auth != 'none') {
            if ($username) {
                $transport->setUsername($username);
            }

            if ($password) {
                $transport->setPassword($password);
            }
        }

        switch ($auth) {
            case 'plain':
                $transport->setAuthenticators([new PlainAuthenticator()]);
                break;
            case 'login':
                $transport->setAuthenticators([new LoginAuthenticator()]);
                break;
            case 'none':
                break;
            default:
                throw new \InvalidArgumentException('Invalid authentication type: ' . $auth);
        }

        return $transport;
    }

    /**
     * @return array
     */
    protected function validateMagentoEmailSetting()
    {
        $result = $this->error();

        $this->_dataHelper->setTestMode(true);
        $this->_dataHelper->setStoreId($this->getStoreId());
        $this->_dataHelper->setTestConfig($this->getConfig());

        try {
            $this->_email
                ->send(
                    ['email' => $this->fromAddress, 'name' => 'Test from MagePal SMTP'],
                    ['email' => $this->toAddress, 'name' => "MagePal SMTP"]
                );
        } catch (Exception $e) {
            $this->_logger->critical($e);
            $result = $this->error(
                true,
                __('Unable to send test email. Please check your SMTP configuration and try again.')
            );
        } finally {
            $this->_dataHelper->setTestMode(false);
            $this->_dataHelper->setTestConfig([]);
        }

        return $result;
    }

    /**
     * @return array
     */
    public function validateMagentoEmailStatus()
    {
        $result = $this->error();
        // system_smtp_disable

        if ($this->_dataHelper->getScopeConfigValue('system/smtp/disable')) {
            $result = $this->error(
                true,
                __('"Disable Email Communications" is set is "Yes", please set to "NO" in "Mail Sending Setting"')
            );
        }

        return $result;
    }

    /**
     * @return array
     */
    public function validateModuleEmailStatus()
    {
        $result = $this->error();

        if (!$this->getConfig('active')) {
            $result = $this->error(
                true,
                __('SMTP module is not enabled')
            );
        }

        return $result;
    }

    /**
     * Format error msg safely
     *
     * @param string $s
     * @return string
     */
    public function formatErrorMsg($s)
    {
        $escaped = htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        return preg_replace(
            '@(https?://([-\w\.]+[-\w])+(:\d+)?(/([\w/_\.#-]*(\?\S+)?[^\.\s])?)?)@',
            '<a href="https://www.magepal.com/help/docs/smtp-magento/" target="_blank" rel="noopener">$1</a>',
            nl2br($escaped)
        );
    }

    /**
     * @param bool $hasError
     * @param string $msg
     * @return array
     */
    public function error($hasError = false, $msg = '')
    {
        return [
            'has_error' => (bool) $hasError,
            'msg' => (string) $msg
        ];
    }
}
