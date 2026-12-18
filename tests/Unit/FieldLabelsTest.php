<?php

use App\Services\Tot\FieldLabels;
use App\Services\Tot\SubmitReadiness;
use App\Services\Tot\TotFormMapper;

describe('validation messages use the form label, not the database field name', function () {
    it('replaces the Laravel attribute name by the label shown on the form', function () {
        expect(FieldLabels::friendly('business_terms.grievance_email', 'The business terms.grievance email field must be a valid email address.'))
            ->toBe('The Email Address field must be a valid email address.');
    });

    it('also handles plain snake_case names and row numbers', function () {
        expect(FieldLabels::friendly('vendor_details.pin', 'vendor_details.pin is wrong'))->toContain('PIN')->not->toContain('vendor_details')
            ->and(FieldLabels::for('margins.2.vendor_details'))->not->toContain('_');
    });

    it('leaves a message that has no field name alone, and falls back to a readable name for unknown fields', function () {
        expect(FieldLabels::friendly('vendor_details.pin', 'Parent code is invalid.'))->toBe('Parent code is invalid.')
            ->and(FieldLabels::for('x.some_new_field'))->toBe('Some New Field');
    });

    it('is applied to submit errors and to draft errors', function () {
        $msg = ['The business terms.grievance email field must be a valid email address.'];

        expect(app(SubmitReadiness::class)->fromAdmin(['business_terms.grievance_email' => $msg]))
            ->toBe(['business_terms.grievance_email' => 'The Email Address field must be a valid email address.'])
            ->and(app(TotFormMapper::class)->errorsByPath(['business_terms.grievance_email' => $msg], []))
            ->toBe(['business_terms.grievance_email' => 'The Email Address field must be a valid email address.']);
    });
});
