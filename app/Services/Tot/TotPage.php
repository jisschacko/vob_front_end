<?php

namespace App\Services\Tot;

use App\Support\DemoLenientFields;
use App\Support\EnforcementSwitches;
use Illuminate\Support\MessageBag;

/** Everything the TOT page needs to draw a field: value, locked / required state, options, error. Built per request. */
class TotPage
{
    /** The six payment-day fields behind the API's "payment_terms.terms" requirement. */
    private const PAYMENT_DAY_FIELDS = ['days_from_statement', 'days_from_grn', 'y_days', 'z_days', 'b_days', 'sor_days'];

    /** Mandatory in VOB although the Admin's required_fields does not list it yet (docs/ADMIN_PANEL_CHANGES.md "9"). */
    private const EXTRA_REQUIRED = ['vendor_details.entity_type', 'vendor_details.gst_regn_no']; // gst_regn_no: the Admin leaves it out of the list until the type is saved as GST Registered; isRequired() applies the GST Type rule

    /** @var array<string,mixed> */
    private array $values;

    /**
     * @param  array<string,mixed>  $detail  GET /tots/{id}
     */
    public function __construct(
        public readonly array $detail,
        private readonly Masters $masters,
        private readonly TotFormMapper $mapper,
        private readonly MessageBag $errors,
    ) {
        $this->values = $mapper->values((array) ($detail['form'] ?? []));
    }

    public function tot(): array
    {
        return (array) ($this->detail['tot'] ?? []);
    }

    /** The Admin synced the TOT to SAP (the vendor code exists). From here the tracker shows the completion steps instead of the approval stages. */
    public function isSynced(): bool
    {
        return in_array($this->tot()['status'] ?? null, ['synced_to_sap', 'revision_created', 'synced_to_vistex'], true);
    }

    /** The SAP vendor code (`tot_vendor_details.vendor_code`), shown to the vendor as "Your Partner Code". */
    public function partnerCode(): string
    {
        return trim((string) ($this->raw('vendor_details.vendor_code') ?? ''));
    }

    /** Completion steps replace the approval steps only once synced to SAP AND the vendor code is there. */
    public function completionSteps(): ?array
    {
        if (! $this->isSynced() || $this->partnerCode() === '') {
            return null;
        }
        $signedAt = $this->detail['esign']['completed_at'] ?? null;

        return [
            ['key' => 'agreement', 'label' => 'TOT Agreement Completed', 'state' => 'done', 'entered_at' => $signedAt],
            ['key' => 'partner_code', 'label' => 'Your Partner Code : '.$this->partnerCode(), 'state' => 'done', 'entered_at' => null],
        ];
    }

    /** Every signer has signed: the vendor may view the signed agreement (read only). */
    public function signedAgreementAvailable(): bool
    {
        return in_array($this->tot()['status'] ?? null, ['esign_completed', 'synced_to_sap', 'revision_created', 'synced_to_vistex'], true)
            || ($this->detail['esign']['status'] ?? null) === 'completed';
    }

    public function editable(): bool
    {
        return (bool) ($this->tot()['editable'] ?? false);
    }

    /** @return list<string> */
    public function lockedFields(): array
    {
        return array_values((array) ($this->detail['locked_fields'] ?? []));
    }

    public function isLocked(string $path): bool
    {
        return ! $this->editable() || TotFormMapper::isLocked($path, $this->lockedFields());
    }

    /** Only one of the six Vendor Payment Terms may hold a value: the other five are disabled once one is chosen. */
    public function paymentTermDisabled(string $path): bool
    {
        if (! preg_match('/^payment_terms\.(\w+)$/', $path, $m) || ! in_array($m[1], self::PAYMENT_DAY_FIELDS, true)) {
            return false;
        }
        foreach (self::PAYMENT_DAY_FIELDS as $other) {
            if ($other !== $m[1] && filled($this->value("payment_terms.$other"))) {
                return true;
            }
        }

        return false;
    }

    public function isRequired(string $path): bool
    {
        if (preg_match('/^payment_terms\.(\w+)$/', $path, $m) && in_array($m[1], self::PAYMENT_DAY_FIELDS, true)) {
            return false; // the requirement is "at least one of the six", shown once above them
        }
        if ($path === 'vendor_details.gst_regn_no' && $this->raw('vendor_details.gst_type') !== 'GST Registered') {
            return false; // only GST Registered vendors have a GST number to give
        }

        return in_array($path, $this->requiredFields(), true);
    }

    /**
     * The Admin's `required_fields` plus the ones VOB insists on until the Admin lists them too
     * (docs/ADMIN_PANEL_CHANGES.md "Vendor Type mandatory").
     *
     * @return list<string>
     */
    public function requiredFields(): array
    {
        return array_values(array_unique([...(array) ($this->detail['required_fields'] ?? []), ...self::EXTRA_REQUIRED]));
    }

    public function paymentTermsRequired(): bool
    {
        return in_array('payment_terms.terms', $this->requiredFields(), true);
    }

    /**
     * Paths whose stored value came back masked (e.g. the account number on a renewal).
     *
     * @return list<string>
     */
    public function maskedPaths(): array
    {
        $paths = [];
        $walk = function (array $node, string $prefix) use (&$walk, &$paths): void {
            foreach ($node as $key => $value) {
                $path = $prefix === '' ? (string) $key : "$prefix.$key";
                if (is_array($value)) {
                    $walk($value, $path);
                } elseif (is_string($value) && str_contains($value, '*')) {
                    $paths[] = $path;
                }
            }
        };
        $walk($this->values, '');

        return $paths;
    }

    /**
     * Is this document type mandatory? The Admin already resolves this for the vendor's current GST / MSME type:
     * `document_requirements` = [{type, required, uploaded}], `required_documents` = the required type strings.
     * Older "gst_certificate (when GST Registered)" entries are still understood.
     */
    public function documentRequired(string $type): bool
    {
        foreach ((array) ($this->detail['document_requirements'] ?? []) as $requirement) {
            if (is_array($requirement) && ($requirement['type'] ?? null) === $type) {
                return (bool) ($requirement['required'] ?? false);
            }
        }

        foreach ((array) ($this->detail['required_documents'] ?? []) as $entry) {
            if (! is_string($entry) || strtok($entry, ' ') !== $type) {
                continue;
            }
            if (! preg_match('/\(when (.+)\)/', $entry, $m)) {
                return true;
            }

            return in_array($m[1], [$this->raw('vendor_details.gst_type'), $this->raw('vendor_details.msme_type')], true);
        }

        return false;
    }

    /** Value stored at the Admin (display form: bools as Yes/No). */
    public function raw(string $path): mixed
    {
        return data_get($this->values, $path);
    }

    /** True when the Admin returned the value masked ("******1234"): it is not shown, and not sent back unless retyped. */
    public function isMasked(string $path): bool
    {
        $value = $this->raw($path);

        return is_string($value) && str_contains($value, '*');
    }

    /** What to show: the posted value after a failed save, otherwise the stored one. */
    public function value(string $path): mixed
    {
        $old = old('form.'.$path);
        if ($old !== null) {
            return $old;
        }

        if ($this->prefilled($path)) {
            return self::PREFILL;
        }

        return $this->isMasked($path) ? null : $this->raw($path);
    }

    /** Suggested wording for a new TOT; the vendor can change or clear it. */
    public const PREFILL = 'As per agreed terms';

    private const PREFILLED_FIELDS = ['trade_terms.receipt_terms', 'business_terms.pilferage_terms'];

    /** New TOT, nothing saved yet (a saved draft keeps whatever the vendor left, even an empty box) and the field is still empty. */
    private function prefilled(string $path): bool
    {
        return in_array($path, self::PREFILLED_FIELDS, true)
            && $this->editable() && ! $this->isRenewal() && empty($this->detail['draft_saved_at']) && blank($this->raw($path));
    }

    /** Demo mode: this field is not validated and shows a green "Verified" once it has a value. */
    public function demoVerified(string $path): bool
    {
        return DemoLenientFields::is($path);
    }

    public function name(string $path): string
    {
        return 'form['.implode('][', explode('.', $path)).']';
    }

    public function id(string $path): string
    {
        return 'f-'.preg_replace('/[^A-Za-z0-9]+/', '-', $path);
    }

    public function error(string $path): ?string
    {
        return $this->errors->first($path) ?: null;
    }

    /**
     * Select options for a field spec: code => label.
     *
     * @return array<string,string>
     */
    public function options(array $spec): array
    {
        $options = isset($spec['payment_term'])
            ? $this->masters->paymentTermOptions($spec['payment_term'])
            : (isset($spec['master'])
            ? $this->masters->options($spec['master'])
            : (array_is_list($spec['options'] ?? [])
                ? array_combine($spec['options'] ?? [], $spec['options'] ?? [])
                : $spec['options'])); // code => label (e.g. Invoice Frequency)

        $current = $this->raw($spec['path']);
        if (is_string($current) && $current !== '' && ! isset($options[$current]) && ! $this->isMasked($spec['path'])) {
            $options[$current] = $current; // keep a stored value that is no longer in the list
        }

        return $options;
    }

    /**
     * Scope State / Region choices per Scope Type: State => states master, Regional => regions master, PAN India => none.
     *
     * @return array{State: array<string,string>, Regional: array<string,string>}
     */
    public function scopeOptions(): array
    {
        return ['State' => $this->masters->options('states'), 'Regional' => $this->masters->options('regions')];
    }

    /** Options for the Scope State / Region select for the Scope Type currently chosen (plus a stored value no longer listed). */
    public function scopeStateOptions(string $path): array
    {
        $options = $this->scopeOptions()[(string) $this->raw('vendor_details.scope_type')] ?? [];
        $current = $this->raw($path);
        if (is_string($current) && $current !== '' && $options !== [] && ! isset($options[$current])) {
            $options[$current] = $current;
        }

        return $options;
    }

    /** @return array<string,string> */
    public function masterOptions(string $master): array
    {
        return $this->masters->options($master);
    }

    /** @return list<string> */
    public function selectedCodes(string $section): array
    {
        return (array) ($this->values[$section] ?? []);
    }

    /** Posted Yes/No for a category after a failed save, else Yes when stored. */
    public function categoryValue(string $code): string
    {
        $old = old('form.categories.'.$code);

        return $old ?? (in_array($code, $this->selectedCodes('categories'), true) ? 'Yes' : '');
    }

    /** @return array<int,array<string,mixed>> existing rows of a list section, plus blank ones so there is always room to add. */
    public function listRows(string $section, int $minRows): array
    {
        $posted = old('form.'.$section);
        $rows = is_array($posted) ? array_values($posted) : array_values((array) ($this->values[$section] ?? []));

        return array_pad($rows, max($minRows, count($rows) + 1), []);
    }

    /**
     * Margin & Rebate holds one kind of row at a time: material_category (the default), brand or article. A saved TOT opens on the kind its rows use.
     */
    public function marginMode(): string
    {
        foreach (self::MARGIN_MODES as $mode) {
            foreach ($this->listRows('margins', 0) as $row) {
                if (is_array($row) && filled($row[$mode] ?? null)) {
                    return $mode;
                }
            }
        }

        return 'material_category';
    }

    public const MARGIN_MODES = ['article', 'brand', 'material_category'];

    /** @return list<array{id:mixed,type:string,name:string,size:mixed,uploaded_at:mixed}> */
    public function documents(): array
    {
        return array_values((array) ($this->detail['documents'] ?? []));
    }

    public function document(string $type): ?array
    {
        foreach ($this->documents() as $document) {
            if (($document['type'] ?? null) === $type) {
                return $document;
            }
        }

        return null;
    }

    /** Cashfree / demo reference and time the Admin recorded when the bank account was verified. */
    public function bankVerification(): array
    {
        $bank = (array) ($this->detail['form']['bank'] ?? []);

        return ['reference' => $bank['verification_reference'] ?? null, 'verified_at' => $bank['verified_at'] ?? null];
    }

    public function bankStatus(): string
    {
        return (string) ($this->detail['form']['bank']['verification_status'] ?? 'pending');
    }

    /**
     * The "For failed validations" box is offered only after the bank could not confirm the account (status failed), or while it is already
     * ticked (so a saved choice is never hidden). field-verify.js shows it when a check fails and hides it again when the account verifies.
     */
    public function showBankOverride(): bool
    {
        return ! $this->liveVerify() || $this->bankStatus() === 'failed' || in_array($this->raw('bank.validation_failed_override'), ['Yes', true, '1', 1], true);
    }

    /** It was submitted before (so a reviewer has sent it back): the vendor edits again and presses Resubmit. */
    public function isResubmission(): bool
    {
        return $this->editable() && ! empty($this->tot()['submitted_at']);
    }

    /**
     * Where a resubmission will go, e.g. "Pending with legal" (the Admin sends `resubmit_to`: the status of the stage that rejected it).
     */
    public function resubmitTo(): ?string
    {
        $status = $this->detail['resubmit_to'] ?? null;
        if (! is_string($status) || $status === '') {
            return null;
        }

        $name = ['gm_buying' => 'GM Buying'][substr($status, 8)] ?? str_replace('_', ' ', substr($status, 8));

        return str_starts_with($status, 'pending_') ? 'Pending with '.$name : ucfirst(str_replace('_', ' ', $status));
    }

    /**
     * Development only: the Admin reports its own mandatory-check switches in `validation`; tell the tester when they differ from VOB's.
     *
     * @return list<string>
     */
    public function switchMismatches(): array
    {
        // (see liveVerify() below for the background Cashfree checks)
        $admin = $this->detail['validation'] ?? null;
        if (! is_array($admin) || app()->isProduction()) {
            return [];
        }

        $notes = [];
        foreach (['required_fields' => EnforcementSwitches::required(), 'documents' => EnforcementSwitches::documents(), 'skip_third_party' => EnforcementSwitches::skipThirdParty()] as $key => $vob) {
            if (isset($admin[$key]) && (bool) $admin[$key] !== $vob) {
                $notes[] = "Development note: the Admin checks {$key} is ".($admin[$key] ? 'ON' : 'OFF').', this site has it '.($vob ? 'ON' : 'OFF').'.';
            }
        }

        return $notes;
    }

    /** Background Cashfree checks (PAN, GSTIN, IFSC, bank account) while the vendor types. Off in demo mode (those fields then just show "Verified") and when read-only. */
    public function liveVerify(): bool
    {
        return $this->editable() && ! EnforcementSwitches::skipThirdParty();
    }

    /** Which background check a field takes part in: pan | gstin | ifsc | bank, or null. */
    public function verifyKind(string $path): ?string
    {
        if (! $this->liveVerify() || $this->isLocked($path)) {
            return null;
        }

        return match ($path) {
            'vendor_details.pan_no' => 'pan',
            'vendor_details.gst_regn_no' => 'gstin',
            'bank.ifsc' => 'ifsc',
            'bank.account_name', 'bank.account_no', 'bank.account_no_confirm' => 'bank',
            default => null,
        };
    }

    /**
     * The 14 Terms of Trade clauses as the Admin keeps them (the "original" wording): [{key, number, title, text, placeholders}].
     *
     * @return list<array<string,mixed>>
     */
    public function clauseTemplates(): array
    {
        return array_values(array_filter((array) ($this->detail['clause_templates'] ?? []), fn ($t) => is_array($t) && filled($t['key'] ?? null)));
    }

    /** The vendor's edited wording of a clause as stored at the Admin, or null when the original is in use. */
    public function storedClauseEdit(string $key): ?string
    {
        $text = $this->values['clauses'][$key] ?? null;

        return is_string($text) && trim($text) !== '' ? $text : null;
    }

    /** What the clause textarea shows: what was just posted (after a failed save), else the stored edit, else the original. */
    public function clauseText(string $key, string $original): string
    {
        $posted = old('form.clauses.'.$key);

        return is_string($posted) ? $posted : ($this->storedClauseEdit($key) ?? $original);
    }

    /** A renewal (`tot.type` = renew): a new TOT for a new year, filled in from last year's, except the bank account and its documents. */
    public function isRenewal(): bool
    {
        return ($this->tot()['type'] ?? null) === 'renew';
    }

    /** The vendor-facing TOT NO (vendor_details.agreement_no, generated by the Admin); never editable. */
    public function totNo(): string
    {
        return trim((string) ($this->raw('vendor_details.agreement_no') ?? ''));
    }

    /**
     * What the buyer changed in a clause (API `clause_changes`): the pieces as sent ({op: same|del|ins, text}), placeholders filled
     * from business_terms; null when the buyer did not change it. The pieces are never diffed, merged or reordered here.
     *
     * @return list<array{op:string,text:string}>|null
     */
    public function clauseDiff(string $key): ?array
    {
        $diff = $this->detail['clause_changes'][$key]['diff'] ?? null;
        if (! is_array($diff) || $diff === []) {
            return null;
        }

        return array_values(array_map(fn ($piece) => [
            'op' => in_array($piece['op'] ?? '', ['del', 'ins'], true) ? $piece['op'] : 'same',
            'text' => ClauseText::fill((string) ($piece['text'] ?? ''), (array) ($this->values['business_terms'] ?? [])),
        ], array_filter($diff, 'is_array')));
    }

    public function hasClauseChanges(): bool
    {
        foreach (array_keys((array) ($this->detail['clause_changes'] ?? [])) as $key) {
            if ($this->clauseDiff((string) $key) !== null) {
                return true;
            }
        }

        return false;
    }

    public function clauseIsEdited(string $key): bool
    {
        return $this->storedClauseEdit($key) !== null;
    }

    /** Sections the latest rejection pointed at, while the TOT is with the vendor ("Comment added" marker). */
    public function isFlagged(string $sectionKey): bool
    {
        if (! $this->editable()) {
            return false;
        }

        foreach ((array) ($this->detail['flagged_sections'] ?? []) as $section) {
            if (is_array($section) && ($section['key'] ?? null) === $sectionKey) {
                return true;
            }
        }

        return false;
    }

    /**
     * Comments from reviewers who returned the TOT. Before the first submission there can be none, whatever the Admin lists (it also
     * returns system history such as "TOT initiated"), and that system row is never shown as a reviewer comment.
     *
     * @return list<array<string,mixed>>
     */
    public function reviewerComments(): array
    {
        if (empty($this->tot()['submitted_at'])) {
            return [];
        }

        return array_values(array_filter(
            (array) ($this->detail['reviewer_comments'] ?? []),
            fn ($c) => is_array($c) && filled($c['comments'] ?? null) && ! in_array(strtolower((string) ($c['status'] ?? '')), ['tot initiated', 'initiated'], true),
        ));
    }
}
