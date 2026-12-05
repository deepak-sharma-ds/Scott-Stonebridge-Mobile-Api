# Login Issue Resolution Guide

## Issue
Login API returns error: "Invalid email or password. Please check your credentials or register a new account."

Original Shopify error: `UNIDENTIFIED_CUSTOMER`

## Root Cause
The customer account with email `deepak.sharma5@dotsquares.com` does not exist in the Shopify store, or the credentials are incorrect.

## Solutions

### Option 1: Register a New Customer (Recommended for Testing)

Use the registration endpoint to create a new customer account:

```bash
curl --location 'http://127.0.0.1:8000/api/v1/auth/register' \
--header 'Content-Type: application/json' \
--data-raw '{
  "email": "deepak.sharma5@dotsquares.com",
  "password": "<TEST_CUSTOMER_PASSWORD>",
  "first_name": "Deepak",
  "last_name": "Sharma"
}'
```

Expected response:
```json
{
  "success": true,
  "message": "Registration successful",
  "data": {
    "customer": { ... },
    "access_token": "..."
  }
}
```

### Option 2: Create Customer in Shopify Admin

1. Navigate to: `https://scott-stonebridge.myshopify.com/admin/customers`
2. Click "Add customer"
3. Fill in the customer details:
   - Email: `deepak.sharma5@dotsquares.com`
   - First name: Deepak
   - Last name: Sharma
4. Set a password or send an account activation email
5. Save the customer

### Option 3: Use an Existing Customer

Check your Shopify store for existing customers and use their credentials:

1. Go to: `https://scott-stonebridge.myshopify.com/admin/customers`
2. Find an existing customer
3. Use their email and password for testing

### Option 4: Verify Shopify Configuration

Ensure your `.env` file has the correct Shopify credentials:

```env
SHOPIFY_STORE_DOMAIN=scott-stonebridge.myshopify.com
SHOPIFY_STOREFRONT_ACCESS_TOKEN=your-storefront-access-token
SHOPIFY_API_VERSION=2024-07
```

## Testing the Fix

After creating the customer account, test the login again:

```bash
curl --location 'http://127.0.0.1:8000/api/v1/auth/login' \
--header 'Content-Type: application/json' \
--data-raw '{
  "email": "deepak.sharma5@dotsquares.com",
  "password": "<TEST_CUSTOMER_PASSWORD>"
}'
```

Expected success response:
```json
{
  "success": true,
  "message": "Login successful",
  "data": {
    "customer": {
      "id": "...",
      "email": "deepak.sharma5@dotsquares.com",
      "first_name": "Deepak",
      "last_name": "Sharma"
    },
    "access_token": "..."
  }
}
```

## Improvements Made

1. Enhanced error messages in `AuthService.php` to provide user-friendly feedback
2. Added `formatCustomerErrors()` method to translate Shopify error codes into readable messages
3. Common error codes now handled:
   - `UNIDENTIFIED_CUSTOMER` → "Invalid email or password..."
   - `CUSTOMER_DISABLED` → "This customer account has been disabled..."

## Common Shopify Customer Error Codes

- `UNIDENTIFIED_CUSTOMER`: Email/password combination not found
- `CUSTOMER_DISABLED`: Customer account has been disabled by admin
- `INVALID_CREDENTIALS`: Password is incorrect
- `TOO_MANY_REQUESTS`: Rate limit exceeded
- `BLANK`: Required field is missing

## Logs Location

Check these log files for detailed error information:
- `storage/logs/error-2026-02-25.log` - Error logs
- `storage/logs/shopify-2026-02-25.log` - Shopify API logs
- `storage/logs/api-2026-02-25.log` - API request/response logs
