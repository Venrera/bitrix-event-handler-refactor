# Bitrix Workflow Event Handler Refactoring
Refactoring a legacy Bitrix event handler to fix inconsistent triggers and stabilize workflow logic
## Overview
This project shows how a legacy Bitrix event handler was refactored in a real production editorial workflow.

The system reacts to status updates of articles and triggers email notifications to different participants in the pipeline (authors, editors, reviewers, etc.). Additionally, rejected articles are automatically moved to a dedicated section.

## Problem

During production use, the system behaved inconsistently:

* Some of the required events wasn’t triggered at all
* Some events were triggered multiple times
* Email notifications were inconsistent or duplicated
* Business logic depended on how the update was performed

### Root Cause

Bitrix uses different events for updating elements and their properties:

* `OnAfterIBlockElementUpdate`
* `OnAfterIBlockElementSetPropertyValuesEx`

In the original implementation:

* Different handlers were attached to different events
* The same logic was duplicated in multiple places
* Logic depended on `PROPERTY_VALUES`, which is not always available
* Parts of the code were outdated and fragile

As a result, the system behaved unpredictably depending on how data was updated.

## Solution

The goal was to make event handling consistent and reliable.
Instead of splitting logic across multiple handlers, everything was unified into a single flow.

### Key Changes

* Moved all logic into one main handler (statusChange)
* Made SetPropertyValuesEx go through the same logic
* Removed dependency on `PROPERTY_VALUES`
* Prevented duplicate triggers by checking status changes
* Added tracking of previous status to prevent duplicate triggers
* Added protection against recursive calls
* Centralized all status-based logic in one place
* Improved handling of rejected articles (safe section reassignment)
* Separated responsibilities into smaller internal methods

## Code Highlights

### 1. Unified event handling

**Before:**

```php
addEventHandler(..., 'sendMailStatus');
addEventHandler(..., 'handleSetProperties');
```

Logic was split across multiple handlers.

**After:**

```php
public static function handleSetProperties(...) {
    static::statusChange($arFields);
}
```

All logic is processed through a single method.

---

### 2. Removing dependency on PROPERTY_VALUES

**Before:**

```php
if(is_array($arFields['PROPERTY_VALUES'])) {
    // logic
}
```

Worked only in specific cases.

**After:**

```php
static::$arProperties = $obElement->getProperties();
```
Now works regardless of how the update was triggered.

---

### 3. Preventing duplicate triggers

**After:**

```php
if (previousStatus !== currentStatus) {
    // send notifications
}
```

Notifications are only sent when the status actually changes.

---

## Result

* Stable and predictable event handling
* Correct processing for all update scenarios
* No more duplicate notifications
* Reduced code duplication
* Easier to maintain and extend
* More predictable workflow behavior

---

## Future Improvements

* Split logic into separate services (handler, mailer, workflow)
* Replace static state with dependency injection
* Replace switch with a more flexible pattern (e.g. strategy)

---

## Notes

All IDs, sections, and property names were anonymized.
