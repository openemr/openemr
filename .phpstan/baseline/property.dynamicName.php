<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Variable property access on \\$this\\(OpenEMR\\\\Modules\\\\FaxSMS\\\\EtherFax\\\\FaxAccount\\)\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-faxsms/src/EtherFax/FaxAccount.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable property access on \\$this\\(OpenEMR\\\\Modules\\\\FaxSMS\\\\EtherFax\\\\FaxReceive\\)\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-faxsms/src/EtherFax/FaxReceive.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable property access on \\$this\\(OpenEMR\\\\Modules\\\\FaxSMS\\\\EtherFax\\\\FaxStatus\\)\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-faxsms/src/EtherFax/FaxStatus.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable property access on \\$this\\(BaseController\\)\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../interface/therapy_groups/therapy_groups_controllers/base_controller.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable property access on \\$this\\(ESign\\\\Abstract_Model\\)\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../library/ESign/Abstract/Model.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable property access on \\$this\\(ESign\\\\Viewer\\)\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/ESign/Viewer.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable property access on \\$this\\(HTML_TreeMenu_DHTML\\)\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/classes/TreeMenu.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable property access on \\$this\\(HTML_TreeMenu_Listbox\\)\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/classes/TreeMenu.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable property access on \\$this\\(HTML_TreeMenu_Presentation\\)\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/classes/TreeMenu.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable property access on \\$this\\(HTML_TreeNode\\)\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../library/classes/TreeMenu.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable property access on OpenEMR\\\\Billing\\\\Claim\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Billing/X125010837I.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable property access on \\$this\\(OpenEMR\\\\Common\\\\Forms\\\\FormVitals\\)\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Forms/FormVitals.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable property access on \\$this\\(OpenEMR\\\\Cqm\\\\Qdm\\\\BaseTypes\\\\AbstractType\\)\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Cqm/Qdm/BaseTypes/AbstractType.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable property access on \\$this\\(OpenEMR\\\\Events\\\\Patient\\\\Summary\\\\Card\\\\CardModel\\)\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Events/Patient/Summary/Card/CardModel.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable property access on \\$this\\(OpenEMR\\\\Events\\\\Patient\\\\Summary\\\\Card\\\\RenderEvent\\)\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../src/Events/Patient/Summary/Card/RenderEvent.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable property access on \\$this\\(OpenEMR\\\\Events\\\\UserInterface\\\\BaseActionButtonHelper\\)\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Events/UserInterface/BaseActionButtonHelper.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable property access on \\$this\\(OpenEMR\\\\Menu\\\\BaseMenuItem\\)\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Menu/BaseMenuItem.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable property access on OpenEMR\\\\Common\\\\Forms\\\\FormVitals\\.$#',
    'count' => 7,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Common/Forms/FormVitalsValidateTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable property access on object\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Services/Modules/FaxSMS/FaxDocumentSendAuthorizationTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable property access on OpenEMR\\\\Modules\\\\FaxSMS\\\\Controller\\\\RCFaxClient\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Services/Modules/FaxSMS/RCFaxClientRequestInputTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable property access on OpenEMR\\\\Modules\\\\FaxSMS\\\\Controller\\\\RCFaxClient\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Services/Modules/FaxSMS/RCFaxClientSmsBodyEscapingTest.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
