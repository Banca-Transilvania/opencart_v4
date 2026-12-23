<?php

return [
    'received_payment_with_error' => "Payment has failed with message: %s",
    'successful_created_payment' => "Successfully processed payment: %s",
    'started_payment_with_id' => "Started payment: %s",
    'partial_capture_amount' => 'Partially captured amount %s',
    'fully_captured_amount' => 'Successfully captured amount %s',
    'fully_refunded_amount' => 'Successfully refunded amount %s',
    'partial_refunded_amount' => 'Successfully refunded amount partial amount %s',
    'order_locked' => 'This order is being updated by another request. Nothing was sent to the bank. Refresh the page and try again.',
    'invalid_payment_status' => 'Invalid payment status',
    'partial_cancel' => 'Successfully cancel authorization %s',
    'fully_cancel' => 'Successfully cancel authorization/s',
    'updated_status_via_callback' => 'Received payment status: `%s` via callback',
    'updated_loy_status_via_callback' => 'Received loy status: `%s` via callback',
    'insufficient_funds' => 'Insufficient funds.',
    'could_not_save_card' =>  'Could not save card - %s',
    'missing_address_information' => 'Missing address information, please contact the site administrator',
    'amount_mismatch' => 'Payment %s is for %s, which is less than the order total. The order status was not changed. Check the payment before you ship.',
    'amount_mismatch_customer' => 'The paid amount does not match the order total. Please contact the store.'
];