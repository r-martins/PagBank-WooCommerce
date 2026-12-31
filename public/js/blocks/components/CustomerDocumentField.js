import React, { useCallback, useEffect, useRef } from 'react';
import { __ } from '@wordpress/i18n';
import { formatTaxIdForDisplay } from '../../shared/tax-id';

const { useSelect } = window.wp.data;

/** Masked display length: XX.XXX.XXX/XXXX-DV */
const TAX_ID_DISPLAY_MAX_LENGTH = 18;

/**
 * Address fields registered by other plugins through WooCommerce's Additional Checkout Fields API
 * that already hold the customer's CPF/CNPJ. When one of them is filled, it is used as the initial
 * value of the payer document, so the customer does not type the same number twice.
 */
const ADDRESS_DOCUMENT_FIELDS = [
    'checkout-brasil/document', // Ipê Checkout Brasil
];

const getAddressDocument = (address) => {
    if (!address || typeof address !== 'object') {
        return '';
    }
    for (const key of ADDRESS_DOCUMENT_FIELDS) {
        const value = (address[key] || '').toString().trim();
        if (value !== '') {
            return value;
        }
    }
    return '';
};

const CustomerDocumentField = () => {
    const inputRef = useRef(null);
    const editedByUser = useRef(false);

    const addressDocument = useSelect((select) => {
        const store = select('wc/store/cart');
        const customer = store && typeof store.getCustomerData === 'function' ? store.getCustomerData() : null;
        if (!customer) {
            return '';
        }
        return getAddressDocument(customer.billingAddress) || getAddressDocument(customer.shippingAddress);
    }, []);

    useEffect(() => {
        const input = inputRef.current;
        if (!input || !addressDocument || editedByUser.current) {
            return;
        }
        input.value = formatTaxIdForDisplay(addressDocument);
    }, [addressDocument]);

    const handleInput = useCallback((event) => {
        if (event.type === 'input') {
            editedByUser.current = true;
        }
        const input = event.target;
        const formatted = formatTaxIdForDisplay(input.value);
        if (input.value !== formatted) {
            input.value = formatted;
        }
    }, []);

    return (
        <div>
            <p className="form-row form-row-wide">
                <label htmlFor="rm-pagbank-customer-document">{__('CPF/CNPJ', 'rm-pagbank')}</label>
                <input
                    ref={inputRef}
                    id="rm-pagbank-customer-document"
                    name="rm-pagbank-customer-document"
                    type="text"
                    inputMode="text"
                    autoComplete="off"
                    autoCapitalize="characters"
                    className="input-text"
                    placeholder="documento do pagador"
                    maxLength={TAX_ID_DISPLAY_MAX_LENGTH}
                    required
                    onInput={handleInput}
                    onChange={handleInput}
                />
            </p>
        </div>
    );
};

export default CustomerDocumentField;
