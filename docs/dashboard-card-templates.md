# Replacing prescription or insurance card content

Unmarked Twig templates receive the ordinary native card variables. A replacement
`patient/card/rx.html.twig` can declare an empty `lazy_prescription_fragment` block.
Reading `content` as text then loads the native fragment once, even if the template
prints it twice. A replacement that renders its own content avoids that work.

A replacement `patient/card/insurance.html.twig` that supplies the entire policy and
eligibility display can declare an empty `provides_insurance_data` block. It must
supply any data its parent template needs. The native card still dispatches render
injections, supplies the insurance tier labels and honors explicit eligibility
refresh requests. Subclasses supplying their own card variables continue to do so.
