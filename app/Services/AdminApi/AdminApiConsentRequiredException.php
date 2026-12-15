<?php

namespace App\Services\AdminApi;

/** 403 consent_required from the Admin: the vendor has not accepted the current DPDP notice yet. The session is marked so the gate sends them to the notice. */
class AdminApiConsentRequiredException extends AdminApiException {}
