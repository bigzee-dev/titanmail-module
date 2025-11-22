<?php
/**
 * Titan Mail via ResellerClub - WHMCS Provisioning Module
 * Author: Kei Zimmermann
 * Version: 1.0
 */

use WHMCS\Database\Capsule;

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

/**
 * Module configuration
 */
function titanmail_MetaData()
{
    return [
        'DisplayName' => 'Titan Mail (ResellerClub)',
        'APIVersion'  => '1.1',
        'RequiresServer' => false,
    ];
}

/**
 * Module config fields
 */
function titanmail_ConfigOptions()
{
    return [
        'Reseller ID' => [
            'Type' => 'text',
            'Size' => '25',
            'Description' => 'ResellerClub Reseller ID',
        ],
        'API Key' => [
            'Type' => 'password',
            'Size' => '40',
            'Description' => 'ResellerClub API Key',
        ],
       
        'No of Accounts' => [
            'Type' => 'text',
            'Size' => '5',
            'Default' => '1',
            'Description' => '1 for single account, Leave empty for multi accounts',
        ],
        
        'Base API URL' => [
            'Type' => 'text',
            'Size' => '60',
            'Default' => 'https://httpapi.com',
            'Description' => 'Usually https://httpapi.com',
        ],
        'Plan ID' => [
            'Type' => 'text',
            'Size' => '5',
            'Default' => '1',
            'Description' => 'The id of the plan',
        ],
    ];
}

/**
 * Create Account (provision Google Workspace)
 */
function titanmail_CreateAccount($params)
{
    $resellerId = $params['configoption1'];
    $apiKey     = $params['configoption2'];
    $baseUrl    = rtrim($params['configoption4'], '/');
    $planId     = $params['configoption5'];
    $domain     = $params['domain'];
    $client     = $params['clientsdetails'];
    $email      = $client['email'];
    // Check if the customer selected a configurable option quantity
    if (!empty($params['configoptions']['Number of Email Accounts'])) {
        $noAccounts = (int) $params['configoptions']['Number of Email Accounts'];
        logModuleCall('titanmail', 'noOfaccounts', $noAccounts, $client);
    }
    // Else if the module configoption3 is set (single-account products)
    elseif (!empty($params['configoption3'])) {
        $noAccounts = (int) $params['configoption3'];

    }
    // Else fallback to default of 1 (for safety)
    else {
        $noAccounts = 1;
    }

     // Get the billing cycle from WHMCS
    $billingCycle = 
      Capsule::table('tblhosting')
              -> where('id', $params['serviceid'])
              -> value('billingcycle');

    // Convert billing cycle to number of months
    $noOfMonths = getMonthsFromCycle($billingCycle);

    logModuleCall(
        'titanmail',
        'CreateAccount - Start',
        ['domain' => $domain, 
         'email' => $email, 
         'noOfMonths'  => $noOfMonths, 
         'billingCycle'=> $billingCycle ],
         ''
        
    );
   

    // Step 1: Get existing ResellerClub customer
    $url = "$baseUrl/api/customers/details.json?username=$email&auth-userid=$resellerId&api-key=$apiKey";
    $resp = json_decode(@file_get_contents($url), true);

    logModuleCall('titanmail', 'GetCustomer', $url, $resp);

    if (isset($resp['customerid'])) {
        $customerId = $resp['customerid'];
    } else {
        // Step 2: If the customer doesnt exist we create a new customer
        $signupUrl = "$baseUrl/api/customers/signup.json";
        $data = [
            'auth-userid' => $resellerId,
            'api-key' => $apiKey,
            'username' => $email,
            'passwd' => bin2hex(random_bytes(6)),
            'name' => trim($client['firstname'] . ' ' . $client['lastname']),
            'company' => $client['companyname'] ?: 'N/A',
            'address-line-1' => $client['address1'],
            'city' => $client['city'],
            'state' => $client['state'],
            'country' => $client['country'],
            'zipcode' => $client['postcode'],
            'phone-cc' => preg_replace('/\D/', '', $client['phonenumbercc'] ?? '267'),
            'phone' => preg_replace('/\D/', '', $client['phonenumber']),
            'lang-pref' => 'en',
        ];

        logModuleCall('titanmail', 'CreateCustomer', $signupUrl, $data);
        $resp = _tm_post($signupUrl, $data);
        logModuleCall('titanmail', 'CreateCustomerResponse', $signupUrl, $resp);
        // the response is the new customers id number, not an aarray
        if (!is_numeric($resp)) {
            return 'Failed to create ResellerClub customer: ' . $resp;
        }

        $customerId = (int) $resp;
       
    }

    
    // Step 3: Create the order
    $titanmailUrl = "$baseUrl/restapi/product/titanmailglobal/order";
    $data = [
        'auth-userid' => $resellerId,
        'api-key' => $apiKey,
        'customer-id' => $customerId,
        'domain-name' => $domain,
        'additional-param-json' => json_encode([
            "no_of_accounts" => $noAccounts
        ]),
        'plan-id' => $planId,
        'noOfMonths' => $noOfMonths,
        'invoice-option' => 'NoInvoice',
    ];
   
    logModuleCall('titanmail', 'CreateOrder', $titanmailUrl, $data);
    $resp = _tm_post($titanmailUrl, $data);
    $processed = is_string($resp) ? json_decode($resp, true) : $resp;
    logModuleCall('titanmail', 'CreateOrderResponse', $titanmailUrl, $resp,  $processed);
    
    // Get the order id and save it
    if (!empty($processed['entityid'])) {

        $orderIdFromAPI = $processed['entityid'];

        // Save the order id to service properties
        $params['model']->serviceProperties->save([
            'orderid' => $orderIdFromAPI,
        ]);

    } else {
        // Handle unexpected response
        throw new Exception("TitanMail API did not return an entityid");
    }

   if (
    (isset($resp['status']) && strtolower($resp['status']) === 'success') ||
    (isset($resp['actionstatus']) && strtolower($resp['actionstatus']) === 'invoicepaid')
    ) 
    {
        return 'success';
    } else {
        return 'Provisioning failed: ' . json_encode($resp);
    }
}

/**
 * Suspend Account 
 */
function titanmail_SuspendAccount($params)
{
    return 'Suspension not supported by ResellerClub API for Google Workspace';
}

/**
 * Terminate Account
 */
function titanmail_TerminateAccount($params)
{
    
    return 'Termination must be handled manually via ResellerClub panel.';
}

/**
 * Client Area (optional custom info)
 */
function titanmail_ClientArea($params)
{
    // Load stored orderid
    $orderId = $params['model']->serviceProperties->get('orderid');

    // Build API endpoint
    $authUserId = $params['configoption1']; // Your reseller ID
    $apiKey     = $params['configoption2']; // API key
    $productKey = $params['configoption4']; // titanmail / titanmailindia

    $url = "https://httpapi.com/restapi/product/titanmailglobal"
         . "?auth-userid={$authUserId}"
         . "&api-key={$apiKey}"
         . "&order-id={$orderId}";

    // Make GET request
    $serviceDetails = _tm_get($url);

    return [
        'templatefile' => 'clientarea',
        'vars' => [
            'orderid' => $orderId,
            'details' => $serviceDetails,
            'dns_records' => $serviceDetails['dns_records'] ?? [],
        ]
    ];
}

/**
 * Helper POST (with logging)
 */

function _tm_post($url, $data)
{
    $options = [
        'http' => [
            'method'  => 'POST',
            'header'  => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => http_build_query($data),
            'timeout' => 30
        ]
    ];

    $context = stream_context_create($options);
    $result  = @file_get_contents($url, false, $context);
    $decoded = json_decode($result, true);

    logModuleCall(
        'titanmail',
        '_tm_post',
        ['url' => $url, 'data' => $data],
        [
            'raw' => $result,
            'decoded' => $decoded,
            'headers' => isset($http_response_header) ? $http_response_header : 'no headers'
        ]
    );

    return $decoded ?: ['error' => $result];
}

/**
 * Helper GET (with logging)
 */
function _tm_get($url)
{
    $options = [
        'http' => [
            'method'  => 'GET',
            'timeout' => 30,
        ]
    ];

    $context = stream_context_create($options);
    $result  = @file_get_contents($url, false, $context);
    $decoded = json_decode($result, true);

    logModuleCall(
        'titanmail',
        '_tm_get',
        ['url' => $url],
        [
            'raw' => $result,
            'decoded' => $decoded,
            'headers' => isset($http_response_header) ? $http_response_header : 'no headers'
        ]
    );

    return $decoded ?: ['error' => $result];
}

 // Map WHMCS billing cycle to number of months
 
function getMonthsFromCycle($cycle)
{
    switch (strtolower($cycle)) {
        case 'monthly':
            return 1;
        case 'quarterly':
            return 3;
        case 'semi-annually':
        case 'semiannually':
            return 6;
        case 'annually':
            return 12;        
        default:
            return 1; // fallback to 1 month if unknown
    }
}


// function _tm_post($url, $data)
// {
//     $options = [
//         'http' => [
//             'method'  => 'POST',
//             'header'  => "Content-Type: application/x-www-form-urlencoded\r\n",
//             'content' => http_build_query($data),
//             'timeout' => 30
//         ]
//     ];
//     $context = stream_context_create($options);
//     $result  = @file_get_contents($url, false, $context);
//     $decoded = json_decode($result, true);

//     logModuleCall('titanmail', '_tm_post', ['url' => $url, 'data' => $data], ['raw' => $result, 'decoded' => $decoded]);

//     return $decoded ?: ['error' => $result];
// 

