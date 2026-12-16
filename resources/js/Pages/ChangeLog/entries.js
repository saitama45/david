// The content of the Change Log page (/change-log), newest first.
//
// Written for the people who use the system, not for developers: say what changed in the
// process and which business rules now apply. No table, file or code names.
//
// To record a change, add an entry at the top:
//   date     'YYYY-MM-DD' the change was made
//   module   the page or area people know it by
//   type     'new' (shown as New Release) | 'improved' (Enhancements) | 'removed'
//            There is no "Fixed" type: a correction is logged as an enhancement.
//   title    one line, what is different now
//   summary  two or three sentences: what it was like before and what it is like now
//   steps    (optional) the process, in the order a user goes through it
//   rules    (optional) the business rules and conditions that apply
//   affects  who will notice the change

export const changeLog = [
    // ---------------------------------------------------------------- December 16, 2026
    {
        date: '2026-12-16',
        module: 'Adoption Rate Tracking',
        type: 'improved',
        title: 'Export to Excel works on long date ranges with all stores',
        summary:
            'Export to Excel stopped with a memory error on the Overall Adoption Rate tab when the report covered many weeks and many stores, such as August 31 to December 20 for 27 stores. The file now downloads, and the Overall Adoption Rate tab itself loads faster on a long range.',
        steps: [
            'Open Adoption Rate Tracking and choose the dates and the stores.',
            'Open the tab you need and click Export to Excel.',
        ],
        rules: [
            'No rate changed. The page, the Excel file and the dashboard show the same figures as before.',
            'The Excel file still follows the tab, dates, stores and search you selected.',
        ],
        affects: 'Users who open or export Adoption Rate Tracking.',
    },
    // ---------------------------------------------------------------- December 7, 2026
    {
        date: '2026-12-07',
        module: 'Ordering Template Approval',
        type: 'improved',
        title: 'Is For Approval (Mass Orders) can be switched off for CPO, so CPO orders are placed approved',
        summary:
            'The CPO switch was always on and could not be changed, so every CPO order waited as Pending in Mass Orders Approval and showed nowhere else until it was approved. CPO now follows its switch like every other template. Switched off, a CPO order is placed Approved and goes straight to Inbound Orders for the store to receive.',
        steps: [
            'Approve or reject every CPO order still waiting in Mass Orders Approval.',
            'Open Ordering Template Approval and switch off Is For Approval (Mass Orders) on the CPO row.',
            'Place the order in CPO Orders as before. It is created as Approved.',
            'The store receives it in Inbound Orders, where it is listed under Committed with the ordered quantity.',
        ],
        rules: [
            'The switch is set per entity, so TC can place CPO orders approved while Nonos still approves them.',
            'The switch cannot be turned off while a CPO order is still Pending in Mass Orders Approval.',
            'A CPO order still needs no CS commit. CS Commit Required stays not applicable to CPO.',
            'With the switch on, nothing changes: the order waits in Mass Orders Approval, and the last approval commits it.',
            'The store still completes the vendor details and uploads the invoice or receipt in Inbound Orders before receiving.',
            'An approved CPO order can be edited in CPO Orders until the store starts receiving it. CPO Orders has a new Approved tab.',
        ],
        affects: 'Administrators who set up ordering templates, office users who place CPO orders, and stores that receive them.',
    },
    {
        date: '2026-12-07',
        module: 'CPO Orders',
        type: 'improved',
        title: 'Download Order Template lists the items of an entity other than Nonos, such as TC',
        summary:
            'In Create New CPO Order, Download Order Template filled its item list from the Nonos commissary suppliers only (GSI OT-BAKERY, GSI OT-PR, PUL OT-DG and DROPSHIPPING). TC has none of them, so its template came out with the headings and the store columns but no items. An entity without those suppliers now gets the items of its own suppliers.',
        steps: [
            'Open CPO Orders and click Create New CPO Order.',
            'Choose the date, then click Download Order Template.',
            'The template lists the items, one row each, with a column per store.',
        ],
        rules: [
            'In Nonos nothing changes: the template lists the items of GSI OT-BAKERY, GSI OT-PR, PUL OT-DG and DROPSHIPPING, plus any item added under CPO in Supplier Items.',
            'In an entity without those suppliers, such as TC, the template lists the active items of every active supplier of that entity, plus any item added under CPO in Supplier Items.',
            'An inactive supplier and an inactive item are not listed.',
            'Each item is listed once, even when two suppliers carry it.',
            'The same item list is used when searching items to edit a CPO order, and for the Additional Order, Emergency Order and Allocation templates of that entity.',
        ],
        affects: 'Office users of TC, and of any other entity besides Nonos, who place CPO orders.',
    },
    {
        date: '2026-12-07',
        module: 'Suppliers',
        type: 'improved',
        title: 'Changing a Supplier Code in Edit Supplier Details keeps its users, store delivery days, items and cutoff',
        summary:
            'Changing the Supplier Code of a supplier that was already assigned to users ended in an Internal Server Error when Update was clicked, and nothing was saved. The change is now saved, and everything set up under the old code in that entity moves to the new code with it.',
        steps: [
            'Open Suppliers and edit the supplier.',
            'Change the Supplier Code, for example from a temporary code to CPO, and click Update.',
        ],
        rules: [
            'The users who had the supplier under Assign Suppliers keep it under the new code.',
            'The stores whose delivery schedule had the old code keep their delivery days under the new code.',
            'The Supplier Items listed under the old code move to the new code.',
            'The ordering cutoff set for the old code moves to the new code.',
            'Only the entity you are working in changes. A supplier with the old code in another entity, and its setup, stay as they are.',
            'Orders already placed keep their supplier, whatever its code.',
        ],
        affects: 'Administrators who maintain suppliers.',
    },
    {
        date: '2026-12-07',
        module: 'Suppliers',
        type: 'improved',
        title: 'Create New Supplier accepts a Supplier Code or Name already used in another entity, such as CPO for TC',
        summary:
            'A supplier code and name could be used only once in the whole system, so an entity other than Nonos could not create its own CPO. Create New Supplier answered that the name and the supplier code had already been taken, and CPO Orders kept saying that the CPO ordering template was not assigned, because the entity had no CPO to assign. A code and a name now only have to be unique inside the entity you are working in.',
        steps: [
            'Switch to the entity that needs the template, for example TC.',
            'Open Suppliers, click Create, enter the Name and Supplier Code (CPO for CPO Orders) and click Create.',
            'Open Users, edit each person who places CPO orders and tick the new supplier under Assign Suppliers.',
            'Set up the stores that order it and its items, as for any ordering template of that entity.',
        ],
        rules: [
            'Two suppliers of the same entity still cannot share a Supplier Code or a Name. The message reads that another supplier in this entity already has it.',
            'A supplier of one entity is separate from a supplier with the same code in another entity: its users, stores, items and approval settings are set up in its own entity.',
            'Assigning a supplier to a user in one entity does not give the user the supplier of the same code in another entity.',
        ],
        affects: 'Administrators who set up suppliers and users, and office users who place CPO orders in an entity other than Nonos.',
    },
    {
        date: '2026-12-07',
        module: 'Users',
        type: 'improved',
        title: 'Saving a user keeps the branches and suppliers assigned in other entities',
        summary:
            'Users lists only the branches and suppliers of the entity you are working in. Saving a user there removed every branch and supplier the user had in the other entities, so a person who works in Nonos and TC lost their Nonos stores and ordering templates after being edited in TC. Saving now changes the current entity\'s Assign Branches and Assign Suppliers only.',
        rules: [
            'Ticking or unticking a branch or a supplier changes that entity\'s assignment only.',
            'To change a user\'s branches or suppliers in another entity, switch to that entity and edit the user there.',
        ],
        affects: 'Administrators who edit users who work in more than one entity.',
    },
    // ---------------------------------------------------------------- December 2, 2026
    {
        date: '2026-12-02',
        module: 'Month End Count',
        type: 'new',
        title: 'Re-upload Count replaces a month end count that has not been submitted yet',
        summary:
            'Once a store had uploaded its count for a month, a second upload for the same branch was refused, so a wrong file could only be corrected one line at a time on the review page. Month End Count Review now has a Re-upload Count button that replaces the whole count with a new file, as long as the count has not been sent with Submit for Level 1 Approval.',
        steps: [
            'The store opens the uploaded count in Month End Count Review.',
            'The store clicks Re-upload Count, chooses the completed count sheet and clicks Replace Count.',
            'The count of that branch for the same month and MEC Schedule Date is replaced by the new file, and the review shows the new lines.',
            'The store checks the lines and clicks Submit for Level 1 Approval.',
        ],
        rules: [
            'Re-upload Count is offered only while the count is Uploaded. Once it has been submitted for Level 1 approval it can no longer be replaced, and the approver rejects it to send it back for a new upload, as before.',
            'The new file replaces every line. A line that is in the old count but not in the new file is removed.',
            'The same checks as the first upload apply: the upload window or a reopen for the branch, no unfinished transactions in the period, a filed Incident Report when one is owed, and at least one counted quantity.',
            'If the new file is refused, the count already uploaded stays as it was.',
            'Only users with the upload month end count transaction permission see the button.',
            'Uploading again from the Month End Count page is still refused for a branch that has already uploaded, and the message points to Re-upload Count.',
        ],
        affects: 'Store users who upload the month end count.',
    },
    {
        date: '2026-12-02',
        module: 'Month End Count',
        type: 'improved',
        title: 'A count sheet with nothing counted is refused, and such a count cannot be submitted for Level 1 approval',
        summary:
            'A count sheet uploaded before it was filled in, with every Bulk Qty and Loose Qty blank or 0, was accepted and listed as Uploaded with zero quantities. Such a file is now refused with a message, and nothing is saved. A count already saved with nothing counted can no longer be sent with Submit for Level 1 Approval.',
        rules: [
            'A count sheet is refused when none of its lines has a Bulk Qty or Loose Qty other than 0. The message reads: The count sheet has no quantities: every Bulk Qty and Loose Qty is blank or 0. Enter the quantities you counted, then upload it again.',
            'A 0 on some lines is still accepted when at least one line has a quantity, since 0 means none of that item was on hand.',
            'Submit for Level 1 Approval is refused while every line of the count shows 0 for both Bulk Qty and Loose Qty, and Month End Count Review shows the warning This count has no quantities.',
            'Such a count is corrected with Re-upload Count, or by entering the quantities on Month End Count Review for users allowed to edit count lines.',
        ],
        affects: 'Store users who upload the month end count.',
    },
    // ---------------------------------------------------------------- November 23, 2026
    {
        date: '2026-11-23',
        module: 'MEC Approval 2nd Level',
        type: 'improved',
        title: 'Approve at MEC Approval 2nd Level puts a counted Sub-Prep into the stock of its raw materials, not into the Sub-Prep',
        summary:
            'When a count with a Sub-Prep (such as SP-0001 Matcha Prep Mix) was approved at Level 2, the stock of the Sub-Prep itself was set to the quantity counted, and the raw materials inside it were set to what was found loose only. A Sub-Prep holds no stock of its own, so the quantity inside it now goes to its raw materials, and the Sub-Prep\'s stock is set to 0.',
        steps: [
            'The store counts its Sub-Preps in the month end count as before, for example 1.0286 Batch of Matcha Prep Mix.',
            'The approver clicks Approve in MEC Approval 2nd Level.',
            'Each raw material counted in the same count is set to what was found loose, plus what is inside the Sub-Preps counted. With 40 Gm of matcha powder in 1 Batch of Matcha Prep Mix, 100 Gm of powder found loose and 1.0286 Batch of mix counted make 141.144 Gm of powder.',
            'The Sub-Prep\'s own stock is set to 0.',
        ],
        rules: [
            'The quantity inside a Sub-Prep is added only to the raw materials counted in the same count. A raw material that was not counted keeps its stock as it is, which already includes what went into the Sub-Prep, since preparing a mix takes nothing out of stock.',
            'The part inside the Sub-Preps shows in the stock history as its own line after the raw material\'s count, naming the Sub-Preps it came from.',
            'Approval stops with a message when a Sub-Prep is counted in a unit that cannot be converted to the unit of its BOM.',
            'A count approved before this change is corrected the same way, dated on the day it was approved.',
        ],
        affects: 'MEC Level 2 approvers, and stores that count their own mixes.',
    },
    {
        date: '2026-11-23',
        module: 'Inventory Movement Report',
        type: 'improved',
        title: 'A Sub-Prep such as Matcha Prep Mix is no longer listed: its counts, sales and wastage are shown in the raw materials on its BOM',
        summary:
            'A prep mix the store makes itself (a Sub-Prep, such as SP-0001 Matcha Prep Mix) was listed as an item of its own, with its own Beg Bal Qty, Sales Qty and Actual MEC, because it is on the SAP Masterlist and the month end count. A Sub-Prep holds no stock of its own, so it is now never listed. Everything recorded under it is shown in the raw materials it is made of, using its BOM in the BOM List.',
        rules: [
            'The BOM Qty of a Sub-Prep is for one unit of the Sub-Prep, the UOM of its POS item. For example, if 1 Batch of Matcha Prep Mix is 30 Gm of matcha powder and 400 Gm of sugar, a count of 2 Batch adds 60 Gm to the matcha powder and 800 Gm to the sugar.',
            'A quantity of the Sub-Prep in another unit is converted through its SAP Masterlist units first. With 430 Gm = 1 Batch, 215 Gm counted is 0.5 Batch.',
            'This applies to Beg Bal Qty and Actual MEC (the Sub-Prep was counted), Sales Qty (a product whose BOM uses the Sub-Prep was sold) and Wastage Qty (wastage recorded against the Sub-Prep).',
            'A count of a Sub-Prep is added to Beg Bal Qty and Actual MEC only for the raw materials counted in the same count, the same rule MEC Approval 2nd Level uses for stock.',
            'Under each such figure a line marked Sub-Prep shows how much of it came from which Sub-Prep. Clicking the figure lists those transactions too, marked "through Sub-Prep".',
            'A quantity of the Sub-Prep in a unit its SAP Masterlist units do not convert is left out of the figures and shown under the UOM as excluded, for example "Excl. PC of SP-0001".',
            'A raw material whose only movement in the period came through a Sub-Prep sold or wasted is now listed.',
            'Only a Sub-Prep that has a BOM in the BOM List is broken down. A Sub-Prep without a BOM is still listed as an item of its own.',
        ],
        affects: 'Users of the Inventory Movement Report, and stores that prepare their own mixes.',
    },
    {
        date: '2026-11-23',
        module: 'Store Transactions',
        type: 'improved',
        title: 'A sale of a product whose BOM uses a Sub-Prep deducts the raw materials of the Sub-Prep',
        summary:
            'A product\'s BOM may list a Sub-Prep instead of its raw materials, for example a drink using 43 Gm of Matcha Prep Mix. Such a sale would have deducted the Sub-Prep itself, so its stock went below zero while the matcha powder it is made of was never deducted. Each sale now deducts the raw materials on the Sub-Prep\'s BOM instead, and the Sub-Prep\'s own stock is not touched.',
        rules: [
            'The raw materials are deducted in proportion. With 1 Batch = 430 Gm made of 30 Gm of matcha powder, 2 cups using 43 Gm each use 0.2 Batch, so 6 Gm of matcha powder is deducted.',
            'A Sub-Prep made with another Sub-Prep is broken down until only raw materials are left.',
            'A sale is skipped, with the reason in the skipped rows, when the unit in the product\'s BOM cannot be converted to the unit of the Sub-Prep\'s BOM.',
            'Returns add the same raw materials back.',
        ],
        affects: 'Stores whose products use a prep mix, and anyone reading stock on hand.',
    },
    {
        date: '2026-11-23',
        module: 'Wastage Record',
        type: 'improved',
        title: 'The item search lists a Sub-Prep only once, as the Sub-Prep, and no longer as a SAP Masterlist item',
        summary:
            'A Sub-Prep that is also on the SAP Masterlist (such as SP-0001 Matcha Prep Mix) appeared twice in the item search: as the Sub-Prep and as a plain item. Wasting the plain item deducted the mix itself instead of what it is made of. Now only the Sub-Prep row is offered, and approving its wastage deducts the raw materials on its BOM, as before.',
        affects: 'Store users who record wastage, and wastage approvers.',
    },
    {
        date: '2026-11-23',
        module: 'Qty Variance / Cost Variance Report',
        type: 'improved',
        title: 'A counted Sub-Prep is no longer a row: its count is in the Actual Inventory of its raw materials',
        summary:
            'A Sub-Prep counted in the month end count (such as SP-0001 Matcha Prep Mix) was a row of its own. It is now left out, and what was counted is added to the Actual Inventory of the raw materials on its BOM, the same figures as the Inventory Movement Report.',
        rules: [
            'A raw material is listed when it was counted itself. Its Actual Inventory includes what is inside the Sub-Preps counted.',
        ],
        affects: 'Users of the Qty Variance / Cost Variance Report.',
    },
    {
        date: '2026-11-23',
        module: 'Inbound Orders',
        type: 'improved',
        title: 'Upload Image and Attach Image make a large phone photo of the delivery receipt smaller automatically',
        summary:
            'A phone photo of a delivery receipt is usually 3 to 12 MB, and Image Attachments takes at most 2 MB, so the upload was refused as too large and the store had to resize the photo first. The photo is now made smaller on the device before it is uploaded: a 10 MB photo becomes less than 1 MB and stays readable. This applies to Upload Image in Inbound Orders, Attach Image in Interco Receiving and a photo chosen in Upload Invoice / Receipt.',
        steps: [
            'Open the delivery in Inbound Orders (or the transfer in Interco Receiving).',
            'Click Upload Image (Attach Image in Interco Receiving) and choose the photo of the delivery receipt.',
            'The page shows "Making the photo smaller for upload..." for a moment, then the preview and how much smaller the photo became.',
            'Click Upload Image (Upload in Interco Receiving).',
        ],
        rules: [
            'Only photos (JPG or PNG) are made smaller. A photo that is already small is uploaded as it is.',
            'A PDF is not made smaller. Image Attachments still takes photos only, and Upload Invoice / Receipt takes a PDF of up to 5 MB as it is.',
            'The upload button stays off until the photo is ready.',
        ],
        affects: 'Store users who upload delivery receipts in Inbound Orders and Interco Receiving.',
    },
    {
        date: '2026-11-23',
        module: 'Email Notifications',
        type: 'new',
        title: '"Wastage approved" email: the store\'s Wastage Approval Email is told when a wastage gets its final approval',
        summary:
            'Nobody outside the approver was told when a wastage was approved. Email Notifications now has a "Wastage approved" switch, and Store Branches has a new Wastage Approval Email field. While the switch is on, each wastage that gets its final approval is emailed to the addresses in that field, with what was approved and its cost.',
        steps: [
            'Open Store Branches, edit the store and type the addresses in Wastage Approval Email. Separate several addresses with commas.',
            'Open Email Notifications, tick "Wastage approved" and click Save Settings.',
            'The approver approves the wastage in Wastage Approval 1st Level (or Wastage Approval 2nd Level when Wastage Settings asks for two levels).',
            'The addresses receive a no-reply email with the Wastage #, store, Wastage Date, who filed it, who approved it and when, the remarks, the total cost, and each line: Item Code, Item Name, UOM, Approved Qty, Cost, Total Cost and Reason.',
        ],
        rules: [
            'The email is sent only for the final approval. While Wastage Settings asks for two levels, the Level 1 approval sends nothing and the Level 2 approval sends the email.',
            'The email goes only to the Wastage Approval Email of the store of the wastage. The Head Chef, Director of Operations, VP of Operations and AOM emails do not receive it.',
            'A store with no Wastage Approval Email gets no email, and so does every store while the switch is off.',
            'Wastage Approval Email takes email addresses only. A name or any other text is refused when the store is saved.',
            'The approval never waits for the email. When the email cannot be sent, the wastage stays approved.',
        ],
        affects: 'Managers who want to know when a wastage of their stores is approved, and the administrators who set up Store Branches and Email Notifications.',
    },
    {
        date: '2026-11-23',
        module: 'Mass Orders',
        type: 'improved',
        title: 'Mass Orders uses the cost of the unit ordered, also for an item listed in more than one unit',
        summary:
            'When a supplier lists an item in two units, each at its own cost, an uploaded order line could take the cost of the other unit. Frozen - Strawberry ordered in Pack was costed 0.19, the cost of one Gm, instead of 187, the cost of one Pack. Each line now takes the cost of its own unit, and Add Item on the order edit page lists each unit as its own choice.',
        rules: [
            'The cost of a line is the Supplier Items cost of the item in the unit of that line.',
            'When the supplier has no cost for that unit, the cost of another unit of the same item is converted through the SAP Masterlist: 0.06 per Gm is 60.00 per Pack of 1,000 Gm. When neither exists, the cost is left at 0.',
            'An order holds each item in one unit. Add to Orders refuses an item that is already on the order in another unit, and says which unit to change instead.',
            'Orders uploaded before this change keep the cost they were saved with.',
        ],
        affects: 'Office users who upload and edit Mass Orders, mostly for TC items listed in more than one unit.',
    },
    {
        date: '2026-11-23',
        module: 'Inventory Movement Report',
        type: 'improved',
        title: 'Inventory Movement Report shows every item in its SAP base unit, also when SAP gives that unit only in a conversion',
        summary:
            'When the SAP Masterlist gives the larger unit of an item only in a conversion, such as 6 Slice = 1 Loaf or 250 Gm = 1 Bag, the report showed the item in the small unit (Slice, Pc, Gm) instead of its SAP base unit. It now shows it in the SAP base unit, as the UOM column says: 21 Slice of Lemon Loaf sold shows as 3.5000 Loaf, and 26 Pc of Filter - Coffee Filter V60 as 0.2600 Pack.',
        rules: [
            'The SAP base unit of an item is the unit its conversions in the SAP Masterlist point to.',
            'Every column of the row, from Ordered to Actual MEC, Adjustment and Final Variance, is in that unit. The list behind each underlined figure and the Excel and PDF exports use the same unit.',
            'Only the unit the figures are shown in has changed. Stock is kept as before, and no quantity changes in value.',
        ],
        affects: 'Office and accounting users who read the Inventory Movement Report, mostly for TC items.',
    },
    {
        date: '2026-11-23',
        module: 'Qty Variance / Cost Variance Report',
        type: 'improved',
        title: 'Qty Variance / Cost Variance Report shows every item in its SAP base unit, also when SAP gives that unit only in a conversion',
        summary:
            'The report takes its quantities from the Inventory Movement Report, so items whose SAP base unit appears only in a conversion, such as 250 Gm = 1 Bag, were shown in the small unit (Gm). They are now shown in the SAP base unit (Bag), and priced per that unit.',
        rules: [
            'The cost is the supplier cost of that unit, or the supplier cost of another unit of the same item converted to it.',
        ],
        affects: 'Office and accounting users who read the Qty Variance / Cost Variance Report, mostly for TC items.',
    },
    {
        date: '2026-11-23',
        module: 'Month End Count Templates',
        type: 'improved',
        title: 'Upload on Month End Count Templates accepts a Bulk UOM that SAP gives only as the base of a conversion',
        summary:
            'A row whose Bulk UOM appears in the SAP Masterlist only as the base unit of a conversion, such as Bag in 250 Gm = 1 Bag or Loaf in 6 Slice = 1 Loaf, was left out of the list without a word. The TC list of 64 items imported only 9 of them. Those rows are now imported.',
        rules: [
            'A row is imported when its Item Code has its Bulk UOM in the SAP Masterlist, either as a unit of its own or as the base unit of a conversion.',
            'A row whose Bulk UOM is not in the SAP Masterlist for that Item Code is not imported, and the page says so.',
            'The upload still replaces the list: an item that is not in the file is marked Inactive.',
        ],
        affects: 'Office users who keep the Month End Count Templates, mostly for TC.',
    },
    {
        date: '2026-11-23',
        module: 'Month End Count Templates',
        type: 'improved',
        title: 'Upload on Month End Count Templates lists every row it did not import, with the reason',
        summary:
            'After an upload, the page lists each row that was not imported with its row number, Item Code, Bulk UOM and the reason, however many there are. Before, the reasons were shown for up to 15 rows only; for more, the page showed only a count and a Download button. The message after the upload states how many templates were created, updated and unchanged, and how many rows were not imported.',
        rules: [
            'A row that is already on the list with the same values is counted as unchanged, not as a row that was not imported.',
            'Download List saves the same rows and reasons to a text file. Close hides the list.',
        ],
        affects: 'Office users who upload the Month End Count Templates.',
    },
    {
        date: '2026-11-23',
        module: 'Month End Count',
        type: 'improved',
        title: 'Upload Completed Count Sheet accepts a Bulk UOM that SAP gives only as the base of a conversion',
        summary:
            'A counted line whose Bulk UOM appears in the SAP Masterlist only as the base unit of a conversion, such as Bag in 250 Gm = 1 Bag, was refused as not found in the SAP Masterlist. It is now saved in that unit.',
        rules: [
            'The count is kept in its Bulk UOM. For 250 Gm = 1 Bag, 3 Bag and 125 Gm loose is a count of 3.5 Bag.',
            'When MEC Approval 2nd Level approves the count, it is converted into the stock of the item: 3.5 Bag of 250 Gm is 875 Gm.',
        ],
        affects: 'Store users who take the count, mostly at TC stores.',
    },
    {
        date: '2026-11-23',
        module: 'General',
        type: 'improved',
        title: 'An upload or a save no longer loses its result message when the bell counts refresh',
        summary:
            'Every 30 seconds each page refreshes the counts on the bell and in the sidebar. When that refresh ran while an upload or a save was still being processed, the page stopped waiting for it: the work was done, but its result message never appeared and the window stayed open. The refresh now waits until the page is not busy.',
        affects: 'Everyone who uploads files or saves forms, most of all uploads that take several seconds.',
    },
    {
        date: '2026-11-23',
        module: 'Month End Count Templates',
        type: 'improved',
        title: 'The Category 1 column is now called Classification',
        summary:
            'The column that was headed Category 1 is now headed Classification, everywhere it appears. Only the name changed: the values already saved are kept as they are, and Category 2 keeps its name.',
        steps: [
            'On Month End Count Templates, the list, the Create and Edit forms, the Excel export and the upload template show Classification.',
            'On Month End Count, the template the store downloads has a Classification column, and Month End Count Review shows it under the same name.',
            'MEC Approval 1st Level and MEC Approval 2nd Level show the column as Classification.',
        ],
        rules: [
            'A file saved before the change, with its column still headed Category 1, can still be uploaded. Its values are read as the Classification.',
        ],
        affects: 'Office users who keep the Month End Count Templates, store users who take the count, and the approvers of both levels.',
    },

    // ---------------------------------------------------------------- November 22, 2026
    {
        date: '2026-11-22',
        module: 'Wastage Record',
        type: 'new',
        title: 'No Wastage for the Day: mark a day the store had no wastage, listed under No Wastage Days',
        summary:
            'Before, a store with nothing to waste simply made no record, and accounting could not tell a day with no wastage from a record not yet made, so they followed it up. Now the store clicks No Wastage for the Day on Create Wastage Record. The mark is saved at once, no items can be recorded for that day, and the day is listed for accounting under the No Wastage Days tab of Wastage Records.',
        steps: [
            'Open Wastage Record and click New Wastage Record.',
            'Select the Store Branch and the Wastage Date.',
            'Click No Wastage for the Day under the Wastage Date, then Yes, no wastage. The mark is saved right away; there is no need to click Save Wastage Record.',
            'The page shows "Marked No Wastage for this day" with who marked it and when, and Search Items, Add Items and Save Wastage Record are locked for that day.',
            'If the day was marked by mistake, click Unmark, then Yes, unmark. The items can then be added and saved as usual.',
            'Accounting opens Wastage Records and clicks the No Wastage Days tab, filtering by store or date.',
            'A day can also be unmarked from that list: click Edit on its row, then Unmark. The Edit page then offers Record wastage for this day, which opens Create Wastage Record with the store and date filled in.',
        ],
        rules: [
            'A day is marked for one store and one Wastage Date at a time, only for a store assigned to you.',
            'A day cannot be marked while the store has a wastage record dated that day. A cancelled record does not count.',
            'The cart must be empty. A store that has items in the cart saves them as a wastage record instead.',
            'A future date cannot be marked, nor a date the store closed with a final approved month end count.',
            'No wastage record can be saved for a marked day. The system refuses it with "This store is marked No Wastage for" the date, until the day is unmarked.',
            'An unmarked day leaves the No Wastage Days list. It can be marked again later if it still has no wastage record.',
            'Marking and unmarking a day need the same permission as creating a wastage record.',
        ],
        affects: 'Store users who record wastage, and accounting who monitor it.',
    },
    {
        date: '2026-11-22',
        module: 'Wastage Settings',
        type: 'new',
        title: 'Out-of-Stock Items on Create: let stores add an item with no stock to a wastage record',
        summary:
            'Before, Search Items on Create Wastage Record listed an item with no stock on hand as "Out of stock, Cannot be added". Wastage Settings now has an Out-of-Stock Items on Create switch. While it is on, such an item shows "Out of stock, Can still be added" and goes into the cart like any other.',
        steps: [
            'Open Wastage Settings while working in the entity to change, for example TC.',
            'Under Out-of-Stock Items on Create, choose Allow out-of-stock items, click Save Changes, then Yes, save settings.',
            'On Create Wastage Record, an item with no stock can now be added.',
            'Once the stores\' stock is complete in the system, choose In-stock items only and save again.',
        ],
        rules: [
            'The switch is set per entity. Turning it on for TC leaves Nono\'s and Coffee Bean Tea Leaf as they were.',
            'It starts off, so every entity keeps the in-stock rule until someone turns it on.',
            'A Sub-Prep whose raw materials are out of stock can also be added while it is on. One that is inactive, has no UOM or has no unit conversion still cannot.',
            'Approving such a wastage takes the item\'s stock on hand below zero, so it follows Negative Stock on Approval: the approver confirms the items going negative, and while that setting is off these wastages cannot be approved.',
        ],
        affects: 'Store users recording wastage in an entity whose stock is not yet complete, such as TC, and the administrators who manage Wastage Settings.',
    },
    {
        date: '2026-11-22',
        module: 'Wastage Record',
        type: 'removed',
        title: 'Search Items no longer lists the ingredients of a finished product',
        summary:
            'Before, typing part of a product name in Search Items on Create Wastage Record also listed the recipe ingredients of every matching POS product under "Ingredients of", with an Add all button. Searching "oat" filled the list with the ingredients of every drink with Oat in its name. Now only the items themselves are listed, and a Sub-Prep, which is still wasted as itself.',
        rules: [
            'Search Items finds items by item code or item name, as before.',
            'A Sub-Prep is found by its POS code or name and added as itself. Its raw materials are deducted on approval, as before.',
            'Any other POS product, a finished good, is not listed, and neither are its ingredients. To waste what went into it, search each item.',
        ],
        affects: 'Store users who record wastage on Create Wastage Record and Edit Wastage Record.',
    },
    {
        date: '2026-11-22',
        module: 'Supplier Items',
        type: 'improved',
        title: 'Update List and Create Supplier Item accept the Base UOM of the item, such as Bag or Case',
        summary:
            'Before, a Unit was accepted only if the SAP Masterlist gave it as an Alt UOM. TC\'s SAP Masterlist states its packs as "1,000 Gm = 1 Bag", where Bag appears only as the Base UOM, so only the smallest units (Gm, Ml, Pc) uploaded and stores had to order in them. Now a Unit that is the item\'s Base UOM is accepted too, so stores can order in Bag, Case or Bottle.',
        steps: [
            'Open Supplier Items and click Update List, or Create New Item for one item.',
            'Give the item its Unit as the SAP Masterlist spells it, either an Alt UOM or the Base UOM, for example Bag for "1,000 Gm per Bag".',
            'Rows listing a Unit the item does not have in the SAP Masterlist are still skipped and listed in the skipped rows.',
        ],
        rules: [
            'The Unit must be an Alt UOM or the Base UOM of the item code in the SAP Masterlist. Capital and small letters do not matter.',
            'Create Supplier Item lists the units that are accepted when you type one that is not, for example "Use one of: Gm, Bag."',
            'A store order in Bag shows the item name in receiving and in CS Mass Commits as for any other unit, and Add Unlisted Item accepts it too.',
            'To keep stores from ordering in the smallest unit, set that row\'s ACTIVE to 0 or leave it out of the upload.',
        ],
        affects: 'Users who upload supplier item lists, most of all for TC, and the stores ordering from them.',
    },
    // ---------------------------------------------------------------- November 21, 2026
    {
        date: '2026-11-21',
        module: 'Supplier Items',
        type: 'improved',
        title: 'Update List: Import Supplier Items now says why an upload imported nothing',
        summary:
            'Before, when an upload was refused or stopped on an error, the Import Supplier Items window closed and no message appeared, so it looked as if nothing had happened. Now the window stays open and the reason is shown in red under the file. An upload that goes through shows its summary on Supplier Items, as before.',
        steps: [
            'Open Supplier Items and click Update List.',
            'Choose the file and click Proceed.',
            'If the window stays open, read the reason under the file, correct it, and click Proceed again.',
        ],
        rules: [
            'You can only import items for suppliers assigned to you in the entity you are working in. With none assigned there, nothing is imported and the message reads, for example, "You have no suppliers assigned in TC, so nothing was imported."',
            'Each supplier belongs to one entity, so the suppliers assigned to you in Nono\'s do not count in TC. An administrator assigns them under Assign Suppliers when editing your user in Users.',
            'If the import stops on an error, the message starts with "Import failed:" followed by the error.',
            'The upload runs straight away while you wait. It is not sent to the Work Queue, so it does not appear there.',
        ],
        affects: 'Users who upload supplier item lists, most of all those starting on a new entity such as TC.',
    },
    {
        date: '2026-11-21',
        module: 'Supplier Items',
        type: 'improved',
        title: 'Update List: a Sort Order filled in by a formula is imported as the number Excel shows',
        summary:
            'Before, a Sort Order filled in by a formula, such as =M2+1 to number the rows one after another, was imported as 0, so every item after the first lost the order the file gave it. Now the import takes the number the formula shows in Excel. A Sort Order typed as a plain number is imported as before.',
        rules: [
            'Any column filled in by a formula is imported as the value the formula shows when the file was last saved.',
            'In the TC list, the formula =M2+1 numbered 273 rows from 1 to 273, and they are now imported as 1 to 273.',
        ],
        affects: 'Users who upload supplier item lists that use a formula in Sort Order or another column.',
    },
    // ---------------------------------------------------------------- November 20, 2026
    {
        date: '2026-11-20',
        module: 'Store Transactions',
        type: 'new',
        title: 'Import Store Transactions: TC uploads its daily sales summary',
        summary:
            'Before, Import Store Transactions only read the POS receipt report that Nono\'s uploads, which TC does not have. Now, while TC is the active entity, it reads the TC daily sales summary: one row per store, date and item with its Qty and Net Sales. The other entities upload the same file as before.',
        steps: [
            'Switch to the TC entity and open Store Transactions.',
            'Click Import Store Transactions. Under Store Transaction Template, click Click to download to get the TC file.',
            'Fill in one row per store, date and item: Store Code, Date, Item Code, Item Name, Actual Item Name, Qty and Net Sales, with the column titles on row 6 as in the template.',
            'Choose the file and click Proceed. The upload is queued, and its result and the rows not posted are on the Work Queue page.',
        ],
        rules: [
            'Store Code is the store\'s location code or branch code. The store must belong to TC and be assigned to you.',
            'Item Code is the POS Code in the POS Masterlist, and the item needs its BOM. Item Name and Actual Item Name are for reference only and are not checked.',
            'Each store and date is posted as one sale, and all of its items post together or none do. One item that is not in the POS Masterlist or has no BOM holds back that store\'s whole day, while the other days in the file still post.',
            'A store and date already uploaded is not posted again, so a file uploaded twice by mistake deducts nothing twice. Its rows are listed with the reason "Sales of this store for this date were already uploaded".',
            'Qty must be a whole number other than 0. A row with both Qty and Net Sales at 0 or blank is ignored. A negative Qty with a negative Net Sales is a returned item, and its ingredients go back to stock.',
            'Net Sales is recorded as the item\'s net total, and its price is Net Sales divided by Qty (6,680.84 for 37 sold is 180.5632).',
            'Each item sold takes its BOM ingredients out of the store\'s stock on the sales date, as every other sales upload does.',
            'A row whose Date cannot be read stops the whole file, and nothing is posted until it is corrected.',
        ],
        affects: 'TC users who upload sales. Sales uploads of Nono\'s and Coffee Bean Tea Leaf are unchanged.',
    },
    // ---------------------------------------------------------------- November 12, 2026
    {
        date: '2026-11-12',
        module: 'Mass Orders',
        type: 'improved',
        title: 'Fruits and Vegetables: Download Order Template now lists a store whose days are set on DTS Delivery Schedules',
        summary:
            'Before, a store left out of the FRUITS AND VEGETABLES template unless its delivery days were set on Delivery Schedules (as DROPSHIPPING), even when DTS Delivery Schedules showed Fruits and Vegetables days for it. Laus Group Complex (NNLGC), set for Monday and Friday on DTS Delivery Schedules only, never showed in the template. Now the days set on either page count.',
        steps: [
            'Open Mass Orders and click Create New Mass Order.',
            'Choose FRUITS AND VEGETABLES as the Ordering Template and pick the Delivery Date.',
            'Click Download Order Template. Every store you are assigned to that receives Fruits and Vegetables on that weekday has its own column.',
        ],
        rules: [
            'A store receives Fruits and Vegetables on a weekday when that day is set for DROPSHIPPING on Delivery Schedules or for Fruits and Vegetables on DTS Delivery Schedules.',
            'The upload, the store list when editing an order, and a request for a Mass order after the ordering cutoff all follow the same days, so a store in the template is accepted when the file is uploaded.',
            'Where the two pages disagree, a store is listed on the days of both. Nono\'s Clark Henry Hotel (NNCHH) is now also listed on Saturday and SM Grand Central (NNSGC) on Tuesday, the extra days DTS Delivery Schedules shows for them.',
            'You still need the store assigned to your user and the FRUITS AND VEGETABLES template assigned to you, and the date must not be closed by a final approved month end count.',
            'Every other Ordering Template still uses only its own days on Delivery Schedules.',
        ],
        affects: 'Office users who place FRUITS AND VEGETABLES mass orders, and the stores that receive them.',
    },
    {
        date: '2026-11-12',
        module: 'DTS Delivery Schedules',
        type: 'improved',
        title: 'Update on DTS Delivery Schedules no longer removes the store from its Mass Orders templates',
        summary:
            'Before, clicking Update on a store in DTS Delivery Schedules erased every delivery day the store had on Delivery Schedules as well, such as GSI OT-PR, PUL OT-DG, DROPSHIPPING, Additional Order or CPO. The store then disappeared from those templates in Mass Orders until someone set its days again. Now Update changes only the Ice Cream, Salmon and Fruits and Vegetables days on that page.',
        steps: [
            'Open DTS Delivery Schedules and click the store to edit.',
            'Set the Ice Cream, Salmon and Fruits and Vegetables delivery days and click Update.',
            'The store keeps the days it has on Delivery Schedules for every Ordering Template.',
        ],
        rules: [
            'DTS Delivery Schedules changes only the Ice Cream, Salmon and Fruits and Vegetables days.',
            'Delivery Schedules remains the page for the days of each Mass Orders Ordering Template.',
            'Days already erased by an earlier Update do not come back by themselves. Set them again on Delivery Schedules.',
        ],
        affects: 'Users who maintain DTS Delivery Schedules, and the stores and office users who order through Mass Orders.',
    },
    // ---------------------------------------------------------------- November 11, 2026
    {
        date: '2026-11-11',
        module: 'BOM List',
        type: 'new',
        title: 'Change History on the BOM List: who changed a recipe or a POS item, when, and what it was before',
        summary:
            'Before, a change to a recipe left no trace when it came from Import POS BOMs, so nobody could tell when a BOM Qty was changed or by whom. Now every change to a BOM line or a POS item is kept in the Change History, from the forms and from the Excel imports alike.',
        steps: [
            'Open BOM List and click Change History, or open a POS item in the POS Masterlist and click History to see only that POS Code.',
            'Each row shows the date and time, who made the change, the POS Code, the item and its BOM UOM, whether the line was Added, Changed or Deleted, and each field before and after, for example BOM Qty: 170 to 150.',
            'The Source column says whether the change was typed in on a form or came from an Excel import, and names the file that was imported.',
            'Narrow the list by POS Code, Item Code, a From and To date, Changed By, Type, Action or Source. Click Clear filters to see everything again.',
            'Click Export to Excel to download the list as filtered, with one row for each field that changed.',
        ],
        rules: [
            'Anyone who can open the BOM List can open the Change History.',
            'Only the fields that really changed are listed. Uploading the same file again adds nothing to the history.',
            'A changed POS Code is allowed and is shown with its old and new code.',
            'A deleted BOM line or POS item keeps its last values in the history.',
            'A repeated line that was allowed from the import review shows as an Excel import with the repeat line allowed.',
            'Changed By lists only people who made a change. Type at least 3 characters of a name, or a shorter name in full.',
            'Each entity sees its own changes.',
            'Changes made on the forms before this release are copied into the history. Changes made by Excel imports before this release were never recorded, so they cannot be shown.',
        ],
        affects: 'Everyone who maintains or reviews recipes in the BOM List and the POS Masterlist.',
    },
    {
        date: '2026-11-11',
        module: 'Inventory Movement Report',
        type: 'improved',
        title: 'A recipe change in the BOM List no longer changes past Sales Qty and Wastage Qty in the Inventory Movement Report',
        summary:
            'Before, the report worked out past sales from the recipe as it is today, so changing a BOM Qty also changed the Sales Qty, Theoretical SOH and Variance of months already counted. Now each sale keeps the recipe it was posted with, and a wasted Sub-Prep keeps the recipe it was approved with, so their figures stay as they were.',
        rules: [
            'Example: a Coffee Latte sold in September used 170 Ml of milk. If its BOM Qty is changed to 150 Ml in October, September still shows 170 Ml for each latte, and only sales after the change use 150 Ml.',
            'The Qty / Cost Variance Report and the Month End Count template read the same figures, so they keep their history too.',
            'The breakdown that opens when a Sales Qty or Wastage Qty is clicked shows the POS Code each sale had when it was posted.',
            'An item taken out of a recipe stays on the report for the months it was still used.',
            'A product sold with no recipe, such as a gift card, stays without ingredients for that sale even if a recipe is added to it later.',
            'A corrected sale uses the recipe in place on the day of the correction.',
            'A receipt held for review uses the recipe in place on the day it finally posts.',
            'Sales recorded before this release are locked in once after the release, at what was deducted from stock when that is known, otherwise at the recipe of that day.',
            'The Order Calculator still uses today\'s recipe, because it plans the next order.',
        ],
        affects: 'Office users who read the Inventory Movement Report, the Qty / Cost Variance Report and the Month End Count, and everyone who edits recipes.',
    },
    {
        date: '2026-11-11',
        module: 'BOM List',
        type: 'improved',
        title: 'BOM List accepts a negative BOM Qty in Import POS BOMs and Create New Item: each sale adds that item back to stock',
        summary:
            'Before, a BOM line with a negative BOM Qty was skipped on import with "BOM Qty must be greater than 0." and refused on Create New Item. Now a negative BOM Qty is accepted. It is for an item a sale gives back instead of using, such as a "No Whip" add-on that returns the whip a drink would normally use.',
        steps: [
            'Open BOM List and import the file in Import POS BOMs, or click Create New Item.',
            'Enter the BOM Qty with a minus sign, for example -0.25. In the import file it may also be written in brackets, as (0.25).',
            'Each sale of that POS item adds the BOM Qty back to the store\'s stock instead of deducting it.',
        ],
        rules: [
            'A BOM Qty of 0 is still refused, with "BOM Qty cannot be 0."',
            'On Create New Item, Recipe Quantity and Total Cost may also be negative. Unit Cost stays 0 or more.',
            'A sale of the POS item adds the item back at the BOM Qty times the quantity sold. A return of that sale takes it back out again.',
            'A Sub-Prep with a negative BOM line adds that item back when its wastage is approved, and that item never blocks the Sub-Prep from being wasted for lack of stock.',
            'The Sales and Wastage figures of the Inventory Movement Report go down by what is added back, so they match the stock.',
        ],
        affects: 'Users who maintain the BOM List, and every store selling or wasting an item whose recipe has a negative BOM Qty.',
    },
    // ---------------------------------------------------------------- November 10, 2026
    {
        date: '2026-11-10',
        module: 'Store Transactions',
        type: 'improved',
        title: 'POS returns now add the returned items back to stock, and a negative quantity like -170 or (170) adds instead of deducting',
        summary:
            'Before, a POS return was held out of the system: the returned sale and its return changed no stock, and a return of a sale already recorded never put anything back. Now the returned sale is recorded like any other sale, and the return adds the ingredients of the returned items back to the store\'s stock. A full return leaves the stock where it was before the sale, and a partial return gives back only what was returned.',
        steps: [
            'The cashier makes a return in the POS.',
            'The automated POS sync records the original sale, which deducts its ingredients.',
            'The sync then records the return as a sale with a negative quantity, which adds the same ingredients back, dated on the sales date.',
            'Store Transactions shows the return with a negative quantity and negative amounts.',
        ],
        rules: [
            'A line with a negative quantity is a returned line. Its ingredients are added back to stock at the recipe quantity in the BOM List, the same quantity a sale deducts. For example, 2 cups returned of a drink that uses 0.5 KG of beans per cup add 1 KG of beans back.',
            'A return adds stock back only after its original sale is recorded in the system. Until then it waits in the Work Queue as an unresolved receipt, and nothing is added.',
            'A voided receipt still changes no stock.',
            'A POS return receipt that also carries a sold (positive) line is held in the Work Queue for review.',
            'In a sales upload, a quantity written as -170 or as (170) is a returned line of 170. Quantity and Base Qty must both be negative, Line Total and Net Total must be zero or negative, and Price stays positive. Otherwise the whole receipt is skipped and listed in the skipped rows file.',
            'Sales totals and the Sales figure of the Inventory Movement Report are net of returns.',
            'Correcting a return reverses what it added and records the corrected return instead.',
        ],
        affects: 'Stores on the automated POS sync, users who upload sales, and anyone reading stock, Store Transactions or the Inventory Movement Report.',
    },
    // ---------------------------------------------------------------- November 6, 2026
    {
        date: '2026-11-06',
        module: 'Email Notifications',
        type: 'new',
        title: 'New Email Notifications page: a no-reply mailbox that emails the store when CS commits a different quantity',
        summary:
            'A store found out that CS committed less (or more) than it ordered only when the delivery arrived. Administration now has an Email Notifications page to set up a no-reply mailbox, and with Commit variance switched on, the store is emailed the items CS Mass Commits committed at a quantity different from what it ordered.',
        steps: [
            'Open Administration > Email Notifications.',
            'Under Outbound Mail (SMTP), fill in the Sender Display Name, the Sender Email Address (a no-reply address), the SMTP Host, Port, Encryption, SMTP Username and SMTP Password. For Gmail, use a 16-character App Password.',
            'Click Test Connection to check the account. Type an address in "Send a test email to" to also receive a test email.',
            'Tick Commit variance under Notifications and click Save Settings.',
            'When CS clicks Confirm All in CS Mass Commits, each store with a committed quantity different from its order gets one email for that order.',
        ],
        rules: [
            'The mailbox only sends. Every email says it is a no-reply email, and replies to it are not read.',
            'The email lists only the items with a variance: Item Code, Item Name, UOM, Ordered, Committed and Variance (Committed minus Ordered). Items committed at the ordered quantity are left out.',
            'It goes to the store\'s Head Chef Email, Director of Operations Email, VP of Operations Email and AOM Email in Store Branches. A store with none of them filled in gets no email.',
            'An item is emailed once at each committed quantity. If CS changes the quantity again and confirms, the store is emailed again.',
            'Confirm All shows how many orders had a variance. A problem with the mailbox never stops the commit.',
            'The password is stored encrypted and is never shown again. Leave it blank when saving to keep the saved one.',
            'Mail Driver "Log only" sends nothing: it is for trying the page out.',
            'The page needs the new "Manage Email Notifications" permission in Roles. Admin has it.',
        ],
        affects: 'Administrators who set up the mailbox, CS users who confirm commits, and the stores\' head chefs, directors, VPs and AOMs.',
    },
    {
        date: '2026-11-06',
        module: 'Store Branches',
        type: 'improved',
        title: 'The store\'s email fields must hold valid email addresses',
        summary:
            'The Head Chef Email, Director of Operations Email, VP of Operations Email and AOM Email of a store took any text. They now receive the store\'s no-reply notifications, so Create and Edit Store Branch accept only valid email addresses there, and a note on the form says what they are used for.',
        rules: [
            'A field that is not an email address is refused with, for example, "The Head Chef Email must be a valid email address."',
            'The fields can still be left blank.',
        ],
        affects: 'Users who create or edit store branches.',
    },
    {
        date: '2026-11-06',
        module: 'General',
        type: 'new',
        title: 'Red counts in the sidebar show what is waiting in Orders, Commits, Wastage and MEC approvals',
        summary:
            'Only the bell showed how many approvals and commits were waiting. The sidebar now shows the same counts as red badges on Mass Orders Approval, CS Mass Commits, DTS Mass Orders, Interco Approval, Store Commits, Wastage Approval 1st and 2nd Level, and MEC Approval 1st and 2nd Level. A closed group, such as Ordering, Inventory, Wastage or MEC, shows the total of the counts inside it.',
        rules: [
            'The counts are the bell\'s: orders, commits and wastage of the current month, and month end counts scheduled this month, that your role and stores can act on. An approver counts only the approval level their role decides.',
            'A count shows only on a page you can open. Clicking it opens that page.',
            'The counts can take up to a minute to change after an approval or commit.',
        ],
        affects: 'Approvers, CS users, and users who commit interco transfers.',
    },
    {
        date: '2026-11-06',
        module: 'Inbound Orders',
        type: 'improved',
        title: 'Edit Receive Details shows the item being edited',
        summary:
            'The Edit Receive Details window opened from Receiving History showed only the quantity and remarks, so it was not clear which item was being changed. It now shows the Item Name, Item Code and unit at the top.',
        affects: 'Store users who receive deliveries.',
    },
    {
        date: '2026-11-06',
        module: 'Inbound Orders',
        type: 'new',
        title: 'Inbound Orders in the sidebar shows how many of today\'s deliveries are still to receive',
        summary:
            'Nothing in the sidebar showed whether a delivery was due today. Inbound Orders now shows a red count of the deliveries whose Delivery Date is today and that have not been received yet, for the stores you can access. While the Receiving group is closed, the count shows next to Receiving.',
        steps: [
            'Look at Inbound Orders under Receiving in the sidebar. Point at the count to see how many deliveries and how many stores it covers.',
            'Click the count to open Inbound Orders on the Committed tab, filtered to today\'s Delivery Date. It lists the same deliveries the count shows.',
            'Clicking the words Inbound Orders still opens the page as before.',
        ],
        rules: [
            'Only deliveries with today\'s Delivery Date that are ready to receive and not received yet are counted. A delivery that is received, due another day, or still waiting for approval or for CS commit is not counted.',
            'A store user counts only the stores assigned to them. An admin counts every store, as in the Inbound Orders list.',
            'The count follows the entity you are logged in to, and starts again each day.',
            'The count can take up to a minute to change after a delivery is received.',
            'It shows only for users who can open Inbound Orders.',
        ],
        affects: 'Store users who receive deliveries, and admins.',
    },
    {
        date: '2026-11-06',
        module: 'Month End Count',
        type: 'removed',
        title: 'The Current SOH column is taken out of the Month End Count template for now',
        summary:
            'The template from Download Count Template had a Current SOH column with the system\'s stock of each item. It is taken out for now, so the template goes from Loose UOM straight to Bulk Qty, Loose Qty and Remarks. The note under Month End Count Template Download that explained Current SOH is hidden too.',
        rules: [
            'Fill in Bulk Qty, Loose Qty and Remarks as before. A template downloaded before this change, with the Current SOH column, still uploads.',
            'Every click on Download Count Template now gets a newly made file. Before, a browser could reuse a template it had downloaded earlier for the same branch.',
            'For a count uploaded from the new template, the Current SOH column on the review page and on the Level 1 and Level 2 approval pages shows 0.',
            'The template still cannot be downloaded while the store has unfinished transactions in the month counted.',
        ],
        affects: 'Store users who take the Month End Count, and its Level 1 and Level 2 approvers.',
    },
    {
        date: '2026-11-06',
        module: 'CPO Orders',
        type: 'new',
        title: 'CPO orders can now be edited with the Edit (pencil) button',
        summary:
            'CPO Orders had only a View button, so a CPO order placed with a wrong quantity, cost, item or vendor had to be rejected and placed again. A CPO order waiting in Mass Orders Approval now has an Edit button, which opens Edit CPO Order. The rules are the same as for editing a mass order.',
        steps: [
            'Open CPO Orders and click the pencil on the order.',
            'Change the Store, Delivery Date or Vendor Name, or the Unit, Quantity or Cost of a line. Remove a line with the trash button, or add an item: type at least 3 characters of its name or code, pick it, then enter its Unit, Quantity and Cost and click Add.',
            'Click Save Changes. The order goes back to CPO Orders and stays in Mass Orders Approval.',
        ],
        rules: [
            'An order can be edited only while it waits for approval. Once its last approval commits it, the Edit button is gone and the system refuses the change with "This order is already committed and can no longer be edited." An order whose receiving has started cannot be edited either.',
            'If an ordering cutoff is set for CPO, an order can be edited only until the first cutoff after it was placed, and Edit CPO Order shows that time.',
            'Every line needs an item from the CPO list, one of that item\'s units, and a Quantity and Cost greater than 0. The same item and unit cannot be on two lines, and the order needs at least one line. Nothing is saved while a line has a problem, and the problem is shown under that line.',
            'The Store can only be one of your stores set up to order CPO. Moving the order to another store gives it that store\'s next order number.',
            'A Delivery Date closed by the store\'s final approved month end count cannot be chosen. An order keeps the date it already has.',
            'One CPO order per store, Delivery Date and vendor, as when placing it. With no vendor, one order per store and Delivery Date.',
            'The Vendor Name stays optional. While it is not changed, the order keeps the TIN and Address it was placed with. Choosing another vendor takes that vendor\'s details.',
            'Saving resets each line\'s approved quantity to the new quantity ordered. An order already approved at Level 1 of 2 or more stays at that level.',
            'Editing needs the new "Edit CPO Orders" permission in Roles, and the CPO ordering template assigned to the user. Roles that could already place CPO orders and edit mass orders have it ticked.',
        ],
        affects: 'Users who place CPO orders, and approvers in Mass Orders Approval, who now see the edited order.',
    },
    // ---------------------------------------------------------------- November 5, 2026
    {
        date: '2026-11-05',
        module: 'Ordering Template Approval',
        type: 'new',
        title: 'New "CS Commit Required" switch keeps a template\'s new orders out of Inbound Orders until CS commits them',
        summary:
            'Inbound Orders listed every approved order, whether CS had committed it or not, and no setting could change that. Ordering Template Approval now has a CS Commit Required switch for each template. While it is on, a new order of that template is not listed in Inbound Orders and cannot be received until CS commits it in CS Mass Commits. The switch is off for every template until someone turns it on, so nothing changes by itself.',
        steps: [
            'Open Ordering Template Approval and turn on CS Commit Required for the template. The page shows the date and time from which it applies.',
            'The order is placed and, if the template needs approval, approved in Mass Orders Approval as usual.',
            'CS commits the order in CS Mass Commits, and the order then appears in Inbound Orders.',
            'The store receives it as usual, with Confirm Receive All and Final Receive All.',
        ],
        rules: [
            'The switch applies only to orders placed after it was turned on. Older orders are listed and received without a commit, as before.',
            'An order is listed as soon as CS commits at least one of its items. It does not wait for all of them.',
            'Only a template that CS commits can have the switch on. CPO, AO, EO, ALOC and DROPS have no CS commit, so their switch stays off with the note "Not applicable: this template has no CS commit."',
            'Turning the switch off releases the orders still waiting, and they appear in Inbound Orders right away.',
            'An order waiting for CS commit can still be opened by a direct link. The page says "This order is waiting for CS commit" and offers no Zero All, Add Unlisted Item, Confirm Receive All, Final Receive All or edit buttons, and the system refuses those actions too.',
            'The delivery receipt and the image can already be added while the order waits.',
            'In the Month End Count, an order waiting for CS commit still holds back the store\'s count. It is shown apart from orders not yet received, for example "2 orders waiting for CS commit", without a link because the store has nothing to open.',
            'In Mass Orders, the items of a waiting order show as TO COMMIT.',
        ],
        affects: 'Office users who manage Ordering Template Approval, CS users who commit orders, and store users who receive orders of a template with the switch on.',
    },
    {
        date: '2026-11-05',
        module: 'Inbound Orders',
        type: 'improved',
        title: 'CPO orders have a required "Vendor Details" section in Inbound Orders, with Vendor Name, TIN # and Address',
        summary:
            'The vendor of a CPO order had to be picked by the person placing the order in CPO Orders, although the store is the one that bought from it. The store now enters it in Inbound Orders. Vendor Name and Address are required before the order can be received, and TIN # is optional.',
        steps: [
            'The store opens the CPO order in Inbound Orders. While something is missing, a red notice at the top says what the store still has to do.',
            'In Vendor Details, type the Vendor Name. From 3 characters, vendors already on the list appear, and picking one fills its TIN # and Address.',
            'Enter the Address, and the TIN # if there is one, then click Save Vendor Details.',
        ],
        rules: [
            'On a CPO order, nothing can be received, confirmed with Confirm Receive All or finalized with Final Receive All until the Vendor Name, the Address, the invoice or receipt and a delivery receipt are all in place.',
            'A Vendor Name that is not on the list yet is added to it when saved, so it can be picked next time in CPO Orders and in Inbound Orders.',
            'A different TIN # or Address entered for a vendor already on the list applies to this order only. The vendor list keeps its own details, which only Edit in CPO Orders changes.',
            'A vendor picked when the order was placed appears already filled in, and the store can correct it.',
            'Only a user with the permission to receive orders, assigned to the order\'s store, can save the details. Other users who can open the order see them without being able to change them.',
            'The details can be saved before the Delivery Date and after Final Receive All.',
            'Zero All still needs none of this, for a purchase that did not arrive.',
        ],
        affects: 'Store users who receive CPO orders.',
    },
    {
        date: '2026-11-05',
        module: 'Inbound Orders',
        type: 'improved',
        title: 'A CPO order has only the "Upload Invoice / Receipt" section, with no separate Image Attachments',
        summary:
            'A CPO order that already had an image showed two sections, Image Attachments and Upload Invoice / Receipt, and still asked for the invoice although that image was often the receipt itself. A CPO order now has only Upload Invoice / Receipt.',
        rules: [
            'An image uploaded earlier under Image Attachments now appears inside Upload Invoice / Receipt and counts as the invoice or receipt, so it does not have to be uploaded again.',
            'That image counts toward the limit of 5 files per order, and also shows as a file in CPO Orders and Mass Orders Approval.',
            'The red notice no longer appears on a CPO order already finalized with Final Receive All, or on one where nothing was received.',
            'Orders of every other ordering template keep the required Image Attachments section as before.',
        ],
        affects: 'Store users who receive CPO orders, and users who check them in CPO Orders.',
    },
    {
        date: '2026-11-05',
        module: 'CPO Orders',
        type: 'improved',
        title: 'Create New CPO Order no longer requires the Vendor Name and Address',
        summary:
            'Create New CPO Order required a vendor before the Excel file could be uploaded, but the person placing the order may not know it yet. Vendor Name and Address are now optional there, and the store enters them in Inbound Orders when it receives the order.',
        rules: [
            'A vendor can still be picked, added with Add New or changed with Edit, and its details then go onto the order. A vendor added with Add New still needs an Address for the vendor list.',
            'One CPO order with no vendor yet can be placed per store and Delivery Date, so the same file uploaded twice is caught and the store is listed as skipped. Picking a vendor places a separate order for that date.',
            'CPO Orders and Mass Orders Approval show "Not entered yet" for the Vendor Name and Address until the store has entered them. Orders placed before CPO Orders existed show this too, in place of "CPO".',
            'Mass Orders Approval can approve a CPO order before its vendor is entered.',
            'A CPO order cannot be received in Inbound Orders until its Vendor Name and Address are entered there.',
        ],
        affects: 'Users who place CPO orders, and approvers in Mass Orders Approval.',
    },
    // ---------------------------------------------------------------- November 4, 2026
    {
        date: '2026-11-04',
        module: 'General',
        type: 'improved',
        title: 'Forms that opened under the page now open in a pop-up window',
        summary:
            'On about thirty pages, a form opened as plain boxes under the page content, where it was easy to miss. These forms now open in a pop-up window in the middle of the screen, with the page dimmed behind it. This covers forms such as Create New Category, the Import windows, Approve Order and Decline Order.',
        rules: [
            'What each form asks for and what it saves have not changed.',
            'Pressing Esc, clicking outside the window or clicking the X closes the window without saving.',
            'A long form scrolls inside its window on a small screen, so its buttons can always be reached.',
        ],
        affects: 'All users.',
    },
    {
        date: '2026-11-04',
        module: 'DTS Mass Orders',
        type: 'improved',
        title: 'Request an exception: the Store and Reason dropdowns can be clicked again',
        summary:
            'In the window that requests a business rule exception, the list of the Store and Reason dropdowns opened but could not be clicked with the mouse, and the search box of the Store list lost what was typed. Both dropdowns now work with the mouse, and the search box keeps what is typed.',
        rules: [
            'This is the same window in DTS Mass Orders ("Missed the cutoff for a date? Request an exception") and in Adoption Rate Tracking.',
            'The rules for who may request an exception and who may approve it have not changed.',
        ],
        affects: 'Users who request a business rule exception.',
    },
    {
        date: '2026-11-04',
        module: 'SAP Masterlist',
        type: 'improved',
        title: 'Manage Types has a new Count in Report Totals field: Yes or No',
        summary:
            'Every item of an item type used to count in the totals of the Qty Variance / Cost Variance Report. Each type in SAP Item Types now says whether it counts. Answering No keeps the items on their list but leaves them out of the totals, so Finance can read the totals without types such as SMALLWARES and CAPEX while the stores still see those items.',
        steps: [
            'Open SAP Masterlist and click Manage Types.',
            'Click Create New Type, or the pencil beside a type.',
            'Choose Yes or No under Count in Report Totals and click Save.',
        ],
        rules: [
            'Count in Report Totals is required. A new type starts on Yes, and every item type that already existed starts as Yes, so the totals only change once someone answers No.',
            'It does not depend on the Inventory Class. A type can be INVENTORIABLE and still be left out of the totals.',
            'It only changes the totals of the Qty Variance / Cost Variance Report. It does not change stock, month end counts or any item on the lists.',
        ],
        affects: 'Users who can open Manage Types in SAP Masterlist, and Finance.',
    },
    {
        date: '2026-11-04',
        module: 'Qty Variance / Cost Variance Report',
        type: 'improved',
        title: 'The Qty Variance, Total Actual Cost and Cost Variance totals leave out types marked No under Count in Report Totals',
        summary:
            'The three totals at the top of the report used to add up every item listed. They now leave out the items of a type marked No under Count in Report Totals, such as SMALLWARES and CAPEX. Those items stay on the list, marked Not in totals, and a line under the totals says what was left out and how much.',
        rules: [
            'An item with no Item Type counts in the totals.',
            'The line under the totals appears only when the list holds items that were left out. For example: These totals leave out CAPEX (1 row marked Not in totals below): Actual Cost 5,000.0000, Cost Variance -5,000.0000.',
            'Export to Excel has a new last column, Counted in Totals. Filtering it on Yes gives the same sums as the totals on the page.',
        ],
        affects: 'Finance and users of the Qty Variance / Cost Variance Report.',
    },
    {
        date: '2026-11-04',
        module: 'SAP Masterlist',
        type: 'improved',
        title: 'Manage Types has a new Inventory Class field: INVENTORIABLE or NON-INVENTORIABLE',
        summary:
            'An item type used to have only a name and a status. Each type in SAP Item Types now also has an Inventory Class, which is either INVENTORIABLE or NON-INVENTORIABLE. It decides which list the items of that type appear on in the Inventory Movement Report and the Qty Variance / Cost Variance Report.',
        steps: [
            'Open SAP Masterlist and click Manage Types.',
            'Click Create New Type, or the pencil beside a type.',
            'Choose the Inventory Class and click Save. The reports use the new setting the next time they are opened.',
        ],
        rules: [
            'Inventory Class is required and has only two values: INVENTORIABLE and NON-INVENTORIABLE.',
            'Every item type that already existed starts as INVENTORIABLE, so no item leaves the reports until someone changes its type.',
            'The setting belongs to the item type of each entity, so each entity decides for its own types.',
            'It only decides which list an item appears on in the two reports. It does not change stock, month end counts or any other report.',
        ],
        affects: 'Users who can open Manage Types in SAP Masterlist.',
    },
    {
        date: '2026-11-04',
        module: 'Inventory Movement Report',
        type: 'improved',
        title: 'Inventory Movement Report has an Inventory Class filter that opens on INVENTORIABLE, and an Item Type column with its own filter',
        summary:
            'The report used to list every item that moved in the period. It now lists one Inventory Class at a time and opens on INVENTORIABLE, so items of a type marked NON-INVENTORIABLE are not listed until that class is selected. A new Item Type column shows the type of each item, and the Item Type filter narrows the list when part of the name is typed.',
        steps: [
            'Open the Inventory Movement Report. The Inventory Class filter shows INVENTORIABLE.',
            'To see the other items, choose NON-INVENTORIABLE and click Search.',
            'To see one type, type part of its name under Item Type, for example CAPEX, and click Search or press Enter.',
            'Click the Item Type heading to sort the report by type.',
        ],
        rules: [
            'An item with no Item Type is listed under INVENTORIABLE and shows a dash in the Item Type column.',
            'The Item Type filter only looks inside the Inventory Class selected. To find a type on the other list, select that class first.',
            'Export PDF and Export Excel hold the list selected on the page, and print the Inventory Class and the Item Type column.',
            'Reset returns to INVENTORIABLE and clears the Item Type filter.',
            'The figures of an item do not change. The Current SOH of the Month End Count template still covers every item.',
        ],
        affects: 'Users of the Inventory Movement Report.',
    },
    {
        date: '2026-11-04',
        module: 'Qty Variance / Cost Variance Report',
        type: 'improved',
        title: 'Qty Variance / Cost Variance Report has an Inventory Class filter that opens on INVENTORIABLE, and an Item Type column you can filter and sort',
        summary:
            'The report used to list every counted item. It now lists one Inventory Class at a time and opens on INVENTORIABLE, so items of a type marked NON-INVENTORIABLE are not listed until that class is selected. A new Item Type column shows the type of each item.',
        steps: [
            'Open the Qty Variance / Cost Variance Report. The Inventory Class filter shows INVENTORIABLE.',
            'To see the other items, choose NON-INVENTORIABLE. The report refreshes by itself.',
            'To see one type, type part of its name in the box under the Item Type heading, for example CAPEX.',
            'Click the Item Type heading to sort the report by type.',
        ],
        rules: [
            'An item with no Item Type is listed under INVENTORIABLE and shows a dash in the Item Type column.',
            'Qty Variance, Total Actual Cost and Cost Variance at the top of the page add up only the items of the list selected.',
            'Export to Excel holds the Inventory Class and the Item Type filter selected on the page and has an Item Type column. Its file name says which list it holds.',
            'Reset Filters returns to INVENTORIABLE and clears the Item Type filter.',
        ],
        affects: 'Users of the Qty Variance / Cost Variance Report.',
    },
    // ---------------------------------------------------------------- October 31, 2026
    {
        date: '2026-10-31',
        module: 'Inbound Orders',
        type: 'improved',
        title: 'CPO orders have a required "Upload Invoice / Receipt" section in Inbound Orders, in place of Image Attachments',
        summary:
            'The invoice or receipt of a CPO order used to be attached by the person who placed the order in CPO Orders, although the store is the one holding it. The store now uploads it in Inbound Orders when it receives the order. On a CPO order, the Image Attachments section is replaced by "Upload Invoice / Receipt", and a red notice at the top of the page says it is still missing.',
        steps: [
            'The store opens the CPO order in Inbound Orders. While nothing is uploaded, a red notice reads "Upload the invoice / receipt of this CPO order".',
            'Click Upload Invoice / Receipt, in the notice or in the "Upload Invoice / Receipt" section, and choose the vendor\'s invoice or receipt.',
            'Click Upload. The file appears in the section, and receiving can start once the delivery receipt is added too.',
        ],
        rules: [
            'On a CPO order, nothing can be received, confirmed with Confirm Receive All or finalized with Final Receive All until the invoice or receipt is uploaded and a delivery receipt is added.',
            'On a CPO order, an image under Image Attachments no longer takes the place of the invoice or receipt. An image uploaded before stays visible, but the invoice or receipt is still asked for.',
            'The file must be a JPG, PNG or PDF of 5 MB or less. Photos are shrunk automatically. An order takes at most 5 files.',
            'Only a user with the permission to receive orders, assigned to the order\'s store, can upload it. The invoice or receipt can be uploaded before the Delivery Date and after Final Receive All.',
            'Zero All still needs no delivery receipt and no invoice or receipt, for a purchase that did not arrive.',
            'Orders of every other ordering template keep the required Image Attachments section as before.',
        ],
        affects: 'Store users who receive CPO orders.',
    },
    {
        date: '2026-10-31',
        module: 'CPO Orders',
        type: 'improved',
        title: 'Create New CPO Order no longer asks for the invoice / receipt',
        summary:
            'Create New CPO Order required the vendor\'s invoice or receipt with the Excel file, but the person placing the order does not hold it: the store does. Step 3 now takes only the completed Excel file, and the store uploads the invoice or receipt in Inbound Orders when it receives the order.',
        rules: [
            'The Invoice / Receipt column of CPO Orders, and the order\'s page in CPO Orders and in Mass Orders Approval, show "Not uploaded yet" until the store has uploaded it.',
            'Mass Orders Approval therefore approves a new CPO order before its invoice or receipt is uploaded. The cost of each line is still typed in from the invoice or receipt when the order is placed.',
            'A CPO order cannot be received in Inbound Orders until its invoice or receipt is uploaded there.',
        ],
        affects: 'Users who place CPO orders, and approvers in Mass Orders Approval.',
    },
    // ---------------------------------------------------------------- October 28, 2026
    {
        date: '2026-10-28',
        module: 'CS Mass Commits',
        type: 'improved',
        title: 'CS Mass Commits Export to Excel works for templates with many stores',
        summary:
            'Export to Excel on CS Mass Commits showed an Internal Server Error when the report had more than 26 columns, which happens on a template that delivers to many stores. The export now downloads the full report whatever the number of stores.',
        rules: [
            'Every store column is included in the file, and each column is sized to fit its contents.',
        ],
        affects: 'Users who export CS Mass Commits.',
    },
    // ---------------------------------------------------------------- October 22, 2026
    {
        date: '2026-10-22',
        module: 'Interco Transfer',
        type: 'improved',
        title: 'Interco Transfer shows a "For Your Confirmation" card, and marks every transfer whose received quantity waits for the sending store',
        summary:
            'When the receiving store got less or more than was sent, the transfer only showed "In Transit" on the list, and the transfers waiting for the sending store\'s answer could only be found by picking "For Your Confirmation" at the bottom of the status filter. The list now has a "For Your Confirmation" card with the count, and each of these transfers carries an orange note beside its status.',
        steps: [
            'Open Interco Transfer. The "For Your Confirmation" card shows how many transfers your store sent that were received short or over. It turns orange while there are any.',
            'Click the card to list only those transfers.',
            'Click the orange note, or the eye icon, to open the transfer and answer it with Confirm or Re-Send under Received Quantity Confirmation.',
        ],
        rules: [
            'The sending store sees "For your confirmation · 1 item" on the transfer. The receiving store sees "Waiting for Glorietta 4 · 1 item" (the sending store\'s name), because only the sending store can answer.',
            'The card and its list count only transfers sent by a store assigned to you.',
            'A transfer leaves the card once every item received short or over has been confirmed or re-sent.',
            'Every card on the page can now be clicked to list its transfers: Total Transfers lists all, and Open, In Transit, Approved and Received list their status.',
            'Nothing moves for an item waiting for confirmation, and neither store can do its Month End Count until it is answered.',
        ],
        affects: 'Store users of both the sending and the receiving store of an interco transfer.',
    },
    // ---------------------------------------------------------------- October 21, 2026
    {
        date: '2026-10-21',
        module: 'Adoption Rate Tracking',
        type: 'improved',
        title: 'Tabs renamed to Order Placement, Order Commitment, Order Receiving, Sales Uploading and Wastage Uploading',
        summary:
            'The five indicator tabs had different names from the rows of the Overall Adoption Rate tab. The tabs and the indicator rows now use the same five names. What each indicator measures, and how it is scored, has not changed.',
        rules: [
            'Ordering Timeliness is now Order Placement.',
            'Commit Order Timeliness (FG & Traded) is now Order Commitment.',
            'Delivery Logging Timeliness is now Order Receiving.',
            'Sales Upload Timeliness is now Sales Uploading.',
            'Wastage Upload Timeliness is now Wastage Uploading.',
            'The Overall Adoption Rate tab and the Adoption Rate chart on the Dashboard list the indicators under the same new names.',
            'The Excel export of a tab is named after its new name, for example adoption-rate-tracking-order-placement-2026-10-21.xlsx.',
            'Saved remarks and links to a tab still work.',
        ],
        affects: 'Management and operations teams who track adoption rates.',
    },

    // ---------------------------------------------------------------- October 20, 2026
    {
        date: '2026-10-20',
        module: 'Interco Transfer',
        type: 'improved',
        title: 'The SOH Stock in Add Items now takes off what the transfer already holds of the item',
        summary:
            'Picking an item that was already in Transfer Items showed the Sender Store\'s full SOH again, so the same stock could be added twice. The SOH Stock now shows what is left: with 1.50 Bag on hand and 0.5 Bag already in the transfer, it shows 1.00, with the note "Sender SOH 1.50, less 0.50 already in this transfer".',
        steps: [
            'Add an item to the transfer with Add to Transfer.',
            'Pick the same item again in Item. SOH Stock shows the Sender SOH less what the transfer already holds.',
            'Add to Transfer accepts a quantity up to that figure. Adding more is refused with "Only 1.00 Bag of the Sender SOH is left for this item".',
        ],
        rules: [
            'Nothing leaves the Sender Store until the transfer is received, so every line in the transfer holds its quantity of the Sender SOH.',
            'Units of one item share one SOH. With 1.50 Bag on hand where 1 Bag is 1,000 Gm, 0.5 Bag in the transfer leaves 1,000 Gm to add in Gm.',
            'Changing a line\'s quantity in Transfer Items is held to the same SOH, less the item\'s other lines.',
            'When the transfer is saved, the lines of one item are added up and checked against the Sender SOH together.',
            'When an interco transfer is edited, the lines already saved hold their quantities the same way.',
        ],
        affects: 'Store users who create or edit interco transfers.',
    },
    {
        date: '2026-10-20',
        module: 'Interco Transfer',
        type: 'improved',
        title: 'Create Store Transfer asks for the Sender Store (source of stocks) first, then the Destination Store',
        summary:
            'The form asked for "My Store" first and the "Sending Store" second, which made it look as if the stock came from My Store. It now asks for the "Sender Store (source of stocks)" first and the "Destination Store" second, so it is clear which store gives the stock and which store receives it.',
        steps: [
            'Open Interco Transfer and create a transfer, or edit one.',
            'Choose the Sender Store (source of stocks): the store the items are taken from.',
            'Choose the Destination Store: the store that receives them. It can be chosen once a Sender Store is chosen.',
            'Add the items. The SOH shown for each item is the Sender Store\'s.',
        ],
        rules: [
            'The Sender Store can be any active store. The Destination Store is one of the stores assigned to you, as My Store was.',
            'The Sender Store and the Destination Store cannot be the same store.',
            'Changing the Sender Store on a new transfer clears the items added so far, because their SOH belonged to the previous Sender Store.',
            'When the transfer is saved, each quantity is checked against the same Sender SOH the page shows. A quantity above it is refused, for example "Insufficient stock for item RM-TC-0031 in the Sender Store. Available: 4.5, Requested: 5."',
        ],
        affects: 'Store users who create or edit interco transfers.',
    },
    {
        date: '2026-10-20',
        module: 'Interco Transfer',
        type: 'improved',
        title: 'Interco transfer quantities can now be below 1, for example 0.5',
        summary:
            'Add to Transfer refused any quantity below 1 with "Quantity must be at least 1 and a valid number", so half a Bag or 0.5 Kg could not be transferred. Any quantity more than 0 is now accepted.',
        rules: [
            'The quantity must be more than 0. A quantity of 0 or less is refused with "Quantity must be more than 0 and a valid number".',
            'The quantity still cannot be more than the Sender Store\'s SOH for that item.',
        ],
        affects: 'Store users who create or edit interco transfers.',
    },
    {
        date: '2026-10-20',
        module: 'Interco Transfer',
        type: 'improved',
        title: 'The Item search of Create Store Transfer now lists items the Sender Store has none of, marked "Out of stock"',
        summary:
            'Typing an item the Sender Store had no stock of, for example "lemon", showed "No items found", as if the item were missing from the masterlists. The search now lists it, greyed out, with "Sender SOH: 0.00", "Out of stock" and "Cannot be added", so it is clear the item exists but the Sender Store has none to send.',
        steps: [
            'Open Interco Transfer and create a transfer, or edit one.',
            'Choose the Sender Store and the Destination Store, then type at least 3 characters of an item in Item.',
            'Items the Sender Store has in stock are listed first, each with its Sender SOH. Items it has none of follow, greyed out.',
        ],
        rules: [
            'The stock shown is always the Sender Store\'s, never the Destination Store\'s. An item the Destination Store has but the Sender Store does not is listed as "Out of stock".',
            'An item marked "Out of stock" cannot be picked. To transfer it, choose a Sender Store that has it.',
            '"No items found" now only means no active item in the SAP Masterlist matches what was typed.',
        ],
        affects: 'Store users who create or edit interco transfers.',
    },
    // ---------------------------------------------------------------- October 19, 2026
    {
        date: '2026-10-19',
        module: 'Ordering Template Approval',
        type: 'improved',
        title: 'The "Is For Approval (Mass Orders)" switch of AO, EO and ALOC can now be turned off',
        summary:
            'Additional Order (AO), Emergency Order (EO) and Allocation (ALOC) were locked into Mass Orders Approval. Their switch can now be turned on or off like any other template. With it off, their orders skip approval and go straight to Inbound Orders.',
        steps: [
            'Open Ordering Template Approval and turn off "Is For Approval (Mass Orders)" for AO, EO or ALOC.',
            'Mass orders placed for that template from then on are Approved right away and appear in Inbound Orders, where they can be received from their Delivery Date.',
            'The store receives them there with Confirm Receive All and Final Receive All, at the ordered quantity. No commit is needed.',
        ],
        rules: [
            'While the switch is on, these orders still wait in Mass Orders Approval, and approving one commits it and opens its receiving, as before.',
            'The switch cannot be turned off while the template still has orders waiting in Mass Orders Approval. The page says how many, for example "AO has 1 mass order(s) waiting in Mass Orders Approval. Approve or reject them first, then switch its approval off."',
            'CPO keeps its switch on, with the note "Always on: CPO orders are checked and committed in Mass Orders Approval." Its costs and invoice are checked there.',
            'Orders already placed keep their status. Turning the switch on again only affects orders placed afterwards.',
        ],
        affects: 'Administrators who manage Ordering Template Approval, and stores ordering AO, EO or ALOC.',
    },
    {
        date: '2026-10-19',
        module: 'Mass Orders Approval',
        type: 'improved',
        title: 'Inbound Orders now receives a mass order at the quantity approved in Mass Orders Approval',
        summary:
            'When an approver changed a quantity in Mass Orders Approval, Inbound Orders still expected the ordered quantity unless someone committed the order in CS Mass Commits, so Confirm Receive All received the old figure. The last approval now becomes the quantity the store is expected to receive.',
        rules: [
            'The Approved quantities of the last approval level become the Committed quantities shown in Inbound Orders. For example, 10 ordered and 6 approved is received as 6 unless the store records a different quantity.',
            'An earlier level\'s quantities do not count until the last level approves.',
            'A commit in CS Mass Commits is not needed to receive. It can still change the quantities after approval.',
            'An item not filled in yet in Inbound Orders follows a new approval of the order too.',
        ],
        affects: 'Stores receiving mass orders in Inbound Orders, and Mass Orders Approval approvers.',
    },
    {
        date: '2026-10-19',
        module: 'Ordering Template Approval',
        type: 'new',
        title: 'New "Approval Levels" column in Ordering Template Approval: choose how many levels approve each template\'s mass orders',
        summary:
            'A template could only be switched on or off for Mass Orders Approval, and one approval was always enough. Each template now also has Approval Levels, from 1 to 3, and its mass orders must be approved at every level in turn. A new "Approvers per Level" panel shows the permissions of each level and the roles that hold them.',
        steps: [
            'Open Ordering Template Approval and switch on "Is For Approval (Mass Orders)" for the template.',
            'Pick 1 level, 2 levels or 3 levels in its Approval Levels column. The choice is saved right away.',
            'Check the "Approvers per Level" panel. Every level the template uses needs a role with that level\'s permission.',
            'In Roles, under Ordering > Regular Mass Orders, give the approvers\' roles the permissions of their level.',
        ],
        rules: [
            'Every template starts at 1 level, so mass orders are approved exactly as before until someone picks more.',
            'Level 1 uses the permissions approvers already have: "approve mass order" and "reject mass order". Level 2 uses "approve mass order level 2" and "reject mass order level 2", and Level 3 uses "approve mass order level 3" and "reject mass order level 3".',
            'A template that waits at a level no role can approve shows "No role can approve Level 2 yet." under its Approval Levels, and the panel shows "No role yet: orders will wait at this level." The admin role holds every permission, so it does not count as a level\'s approver.',
            'A new number of levels applies to orders nobody has approved yet. An order already approved at Level 1 keeps the number of levels it started with.',
            'Approval Levels can only be picked while the template\'s approval switch is on. CPO keeps its switch on and can have levels too.',
        ],
        affects: 'Administrators who manage Ordering Template Approval and Roles.',
    },
    {
        date: '2026-10-19',
        module: 'Mass Orders Approval',
        type: 'new',
        title: 'Mass Orders Approval in levels: "FOR LEVEL 1" and "FOR LEVEL 2" tabs, an "Approval Levels" card and an "Approve Level 1" button',
        summary:
            'One approval used to approve a mass order. For a template set to 2 or 3 Approval Levels, the order now stays Pending until every level has approved it, one level after the other. The page shows a tab for each level, and each order shows where it stands and who approved each level.',
        steps: [
            'The Level 1 approver opens Mass Orders Approval, opens the order and clicks "Approve Level 1". The order stays Pending and moves to the "FOR LEVEL 2" tab.',
            'The Level 2 approver opens the "FOR LEVEL 2" tab, opens the order and clicks "Approve Level 2". At the last level the button is "Approve Level 2" or "Approve Level 3", and the order becomes Approved.',
            'Any level may click "Reject" instead, and the order is rejected for good.',
        ],
        rules: [
            'Each level needs its own permission. A user who cannot approve the level an order is waiting for sees "This order is waiting for its Level 2 approval, which your role cannot give." and no Approve or Reject button.',
            'An approver of a later level only, such as a Level 2 approver, opens the page on that level\'s tab. Everyone else opens on Pending.',
            'Each level can change the Approved quantities. The next level starts from the quantities the previous level approved.',
            'The "Approval Levels" card shows each level as approved or rejected, with who and when, Waiting for approval, or Not yet.',
            'For CPO, AO, EO and ALOC, only the last level\'s approval commits the order and opens its receiving. Earlier levels commit nothing.',
            'The bell\'s Mass Orders Approval count shows an approver only the orders waiting for a level they can approve.',
            'The "FOR LEVEL" tabs and the "Level 1 of 2" line under a Pending order show only while a template uses more than 1 level.',
        ],
        affects: 'Mass Orders Approval approvers, and stores whose mass orders now wait for more than one approval.',
    },
    // ---------------------------------------------------------------- October 17, 2026
    {
        date: '2026-10-17',
        module: 'Users',
        type: 'new',
        title: 'New "Status" field in Users > Edit to make a user Active or Inactive, and an inactive user can no longer log in',
        summary:
            'Users showed whether a user was active, but there was no way to change it, and an inactive user could still log in and work. The Edit page now has a Status field with Active and Inactive, and an inactive user is kept out of the system.',
        steps: [
            'Open Users, click the edit icon of the user and choose Inactive in Status.',
            'Click "Update" and confirm.',
            'To let the user back in, choose Active in Status and update again.',
        ],
        rules: [
            'An inactive user cannot log in. The login page shows "This account is inactive. Ask your administrator to make it active again."',
            'A user made inactive while logged in is signed out on the next click, with the same message.',
            'You cannot make your own account inactive. Inactive cannot be picked on your own account, and the system refuses it too.',
            'The user\'s roles, stores, suppliers and records are kept. Only signing in is stopped.',
            'Users and the user\'s View page show Active as Yes or No.',
        ],
        affects: 'Administrators who manage Users, and users whose account is made inactive.',
    },
    {
        date: '2026-10-17',
        module: 'Sidebar Management',
        type: 'improved',
        title: 'The Announcements tab previews a saved announcement for 30 seconds, and no longer shows every announcement at the top of Sidebar Management',
        summary:
            'Sidebar Management showed every announcement as a banner at the top of the page, as if they were written for it. Now only the pages an announcement is written for show it. After an announcement is saved, the Announcements tab shows a preview of it, as users will see it, for 30 seconds.',
        rules: [
            'The preview appears after "Save Announcement", names the module the announcement is for, and closes by itself after 30 seconds.',
        ],
        affects: 'Administrators who use Sidebar Management.',
    },
    {
        date: '2026-10-17',
        module: 'Sidebar Management',
        type: 'new',
        title: 'New "Announcements" tab in Sidebar Management to show a banner on the pages of a module',
        summary:
            'There was no way to tell users about a change on the page where it happens. Sidebar Management now has an Announcements tab. An announcement is a banner with a title and a message, shown at the top of every page of the module it is written for, to every user who opens it.',
        steps: [
            'Open Sidebar Management and click the "Announcements" tab.',
            'Click "New Announcement". In Module, type at least 3 letters of a sidebar page, for example Mass Orders, and pick it.',
            'Enter the Title and the Message, choose where it is shown (all entities or only the current one) and its color, and set the dates if it should only show for a while.',
            'Click "Save Announcement". The banner shows on that page right away.',
            'To take it down, click "Switch Off", or edit it and set "Show until".',
        ],
        rules: [
            'Module, Title and Message are required. The Message keeps its line breaks, up to 2,000 characters.',
            'The banner also shows on the module\'s other pages, for example an order\'s receiving page under Inbound Orders.',
            'An announcement shows only while Active, from its "Show from" date, and until its "Show until" date when one is set.',
            'Announcements are not deleted. They are switched off, or end on their date.',
            'Only users with the permission "manage sidebar" can open Sidebar Management and write announcements.',
            'Three announcements are already written: on Mass Orders, that CPO moved to CPO Orders and that Additional Order, Emergency Order and Allocation were added, and on Inbound Orders, how Zero All and Final Receive All work.',
        ],
        affects: 'Administrators who use Sidebar Management, and every user of a page with an announcement.',
    },
    {
        date: '2026-10-17',
        module: 'CPO Orders',
        type: 'improved',
        title: 'CPO Orders is given to the roles of users who ordered CPO, and placing a CPO order needs the CPO template assigned to the user',
        summary:
            'The new CPO Orders permissions were only given to the Admin role, so users who ordered CPO in Mass Orders could not open CPO Orders. They are now ticked in Roles for every role whose users were assigned the CPO template, following what that role could do in Mass Orders.',
        rules: [
            'A role with a user assigned the CPO template gets "view cpo orders" when it has "view mass orders", and "create cpo orders" when it has "create mass orders".',
            'As in Mass Orders, placing a CPO order and adding or editing a vendor also need the CPO template assigned to the user in Users. Other members of the same role can open CPO Orders and see the orders of their stores, with a note that the template is not assigned to them.',
            'A user assigned the CPO template later needs a role with these permissions, set in Roles as usual.',
        ],
        affects: 'Users who ordered CPO in Mass Orders, other members of their roles, and administrators who manage Roles and Users.',
    },
    {
        date: '2026-10-17',
        module: 'Sidebar Management',
        type: 'new',
        title: 'New switch in Sidebar Management to show or hide the "Business rules and next actions" panel on every page',
        summary:
            'Ordering, receiving, wastage, month end count and interco pages show a blue panel at the top, titled "Business rules and next actions" or "What happens next?". It could not be turned off. Sidebar Management now has a switch that shows or hides it on every page at once.',
        steps: [
            'Open Sidebar Management.',
            'At the top, under "Business rules and next actions panel", click the button. It reads Shown or Hidden, and the change is saved at once.',
        ],
        rules: [
            'The switch applies to every page and every user, in every entity.',
            'It is on (Shown) until someone turns it off.',
            'Only users with the permission "manage sidebar" can open Sidebar Management and change it.',
            'Hiding the panel does not change any process or business rule. My Actions still lists the work waiting.',
        ],
        affects: 'Every user of ordering, receiving, wastage, month end count and interco pages, and administrators who use Sidebar Management.',
    },
    {
        date: '2026-10-17',
        module: 'Mass Orders',
        type: 'improved',
        title: 'Additional Order (AO), Emergency Order (EO) and Allocation (ALOC) in Mass Orders take any Delivery Date, list the commissary items and are committed by their approval, as CPO was',
        summary:
            'The new Ordering Templates Additional Order (AO), Emergency Order (EO) and Allocation (ALOC) followed the rules of a regular template: only the dates of its ordering cutoff, and only stores delivered on that weekday. They now work the way CPO did in Mass Orders. Any Delivery Date can be picked unless a final approved Month End Count has closed it, the template lists the items of the commissary templates, and every order waits in Mass Orders Approval, where approving it also commits it so the store can receive it.',
        steps: [
            'Open Mass Orders, click "Create New Mass Order" and pick Additional Order (AO), Emergency Order (EO) or Allocation (ALOC) as the Ordering Template.',
            'Pick any Delivery Date that is not crossed out.',
            'Click "Download Order Template", enter the quantities under each store and upload the file as usual. The orders are PENDING.',
            'The approver opens the order in Mass Orders Approval and approves it. It becomes COMMITTED right away, with no step in CS Mass Commits, and the store receives it in Inbound Orders.',
        ],
        rules: [
            'There is no ordering cutoff for these templates. Only dates closed by a final approved Month End Count are refused, store by store.',
            'A store is in the template when it is assigned to you, active, and has the template in its delivery schedule on any day of the week. Add the stores to each template in Delivery Schedules first, or the template has no store columns.',
            'The template lists every active item of GSI OT-BAKERY (GSI-B), GSI OT-PR (GSI-P), PUL OT-DG (PUL-O) and Fruits and Vegetables, plus any item filed under the template itself, once per Item Code.',
            'The cost of each line is the commissary item\'s cost in Supplier Items, for the same unit when there is one.',
            'Every order of these templates waits in Mass Orders Approval. Their switch in Ordering Template Approval is on and cannot be turned off.',
            'Approving an order commits it at the approved quantities and makes it ready to receive. The approver can lower a quantity before approving. A rejected order goes no further.',
            'In the Adoption Rate report, these orders are not scored on commit timeliness, because nobody commits them in CS Mass Commits.',
        ],
        affects: 'Users who place Additional Order, Emergency Order or Allocation mass orders, approvers in Mass Orders Approval, and CS users, who no longer commit these orders.',
    },
    {
        date: '2026-10-17',
        module: 'CPO Orders',
        type: 'new',
        title: 'New page "CPO Orders" under Regular Mass Orders, for purchases from outside vendors with the invoice or receipt attached',
        summary:
            'A CPO purchase used to be placed in Mass Orders by picking CPO as the Ordering Template, with no vendor, no price and no proof of purchase. It now has its own page, CPO Orders, right below Mass Orders. The steps are the same as Mass Orders, but the page also asks which vendor the store bought from, the Cost of each item as shown on the receipt, and a photo or PDF of the invoice or receipt. Every CPO order then waits in Mass Orders Approval.',
        steps: [
            'Open CPO Orders and click "Create New CPO Order". The Ordering Template is already CPO.',
            'Pick the Delivery Date.',
            'In Vendor Name, type at least 3 letters of the vendor and pick it from the list. TIN # and Address are filled in from the vendor.',
            'If the vendor is not on the list yet, click "Add New" and enter its Vendor Name, TIN # and Address. To correct a vendor, pick it and click "Edit".',
            'Click "Download Order Template". Enter the quantity bought under each store, and the Cost of one unit as written on the invoice or receipt.',
            'Choose the filled Excel file, attach the invoice or receipt, and click "Upload and Process". One order is created for each store with a quantity.',
            'The approver opens the order in Mass Orders Approval, checks it against the attached invoice or receipt, and approves or rejects it. Once approved, the order is committed and the store receives it in Inbound Orders as before.',
        ],
        rules: [
            'Vendor Name and Address are required. TIN # is optional.',
            'Vendors can be added and edited from the order form, but not deleted. A vendor with the same name cannot be added twice.',
            'Editing a vendor changes the orders placed from then on. Orders already placed keep the vendor details they were placed with.',
            'Every line with a quantity needs its Item Code, Unit and Cost. The Cost must be more than 0, and the Unit must be a unit of that item.',
            'If any line has a problem, nothing is saved, and the page lists each row to correct, for example "Row 2 (254D9A): the Cost is required."',
            'At least one invoice or receipt is required: JPG, PNG or PDF, up to 5 files of 5 MB each. Phone photos are made smaller automatically before they are sent.',
            'When one file has quantities for several stores, the same invoice or receipt is attached to each store\'s order.',
            'A store can have one CPO order per vendor and Delivery Date. A second one is skipped with the reason. After an order is rejected, it can be placed again.',
            'Only stores assigned to you and set up for CPO in their delivery schedule are in the template. A date closed by a final approved Month End Count is refused for that store.',
            'Every CPO order goes to Mass Orders Approval. The CPO switch in Ordering Template Approval stays on and cannot be turned off.',
            'A CPO order cannot be edited. To correct one, the approver rejects it and the store places it again.',
            'Two new permissions control the page: "view cpo orders" to open it and see the orders, and "create cpo orders" to place orders and add or edit vendors. The Admin role has both. Other roles are given them in Roles, under Regular Mass Orders.',
        ],
        affects: 'Store and office users who buy items from outside vendors, approvers in Mass Orders Approval, and admins who set role permissions.',
    },
    {
        date: '2026-10-17',
        module: 'Mass Orders Approval',
        type: 'improved',
        title: 'Mass Orders Approval shows the vendor and the invoice or receipt of a CPO order',
        summary:
            'A CPO order in Mass Orders Approval used to show only its items and quantities. It now also shows the vendor the store bought from, the Cost of each item, and links to the invoice or receipt, so the approver can check the purchase before approving it.',
        steps: [
            'Open Mass Orders Approval. A CPO order shows "Vendor:" and the vendor\'s name under CPO in the Supplier column.',
            'Click the eye icon. The "Vendor and Invoice / Receipt" box shows the Vendor Name, TIN # and Address, with a link to each attached file.',
            'Compare the UOM, Cost and quantity of each item with the invoice or receipt, then approve or reject.',
        ],
        rules: [
            'The invoice or receipt opens only for admins and for users assigned to the order\'s store.',
        ],
        affects: 'Approvers who use Mass Orders Approval.',
    },
    {
        date: '2026-10-17',
        module: 'Mass Orders',
        type: 'removed',
        title: 'CPO is no longer an Ordering Template in Mass Orders',
        summary:
            'CPO used to be one of the choices in Ordering Template when creating a mass order. It was taken out of Mass Orders and moved to its own page, CPO Orders, which also takes the vendor, the Cost and the invoice or receipt.',
        rules: [
            'CPO orders, including the ones placed before this change, are listed in CPO Orders and no longer in Mass Orders.',
            'An order placed before this change has no vendor, TIN, address or invoice recorded, so its Vendor shows CPO, as it did in Mass Orders.',
            'A CPO order cannot be edited in Mass Orders, and a mass order cannot be moved to the CPO template.',
        ],
        affects: 'Users who placed CPO orders in Mass Orders.',
    },
    // ---------------------------------------------------------------- October 16, 2026
    {
        date: '2026-10-16',
        module: 'Inventory Movement Report',
        type: 'new',
        title: 'New column "Pending Interco Transactions" in the Inventory Movement Report, between Variance and Adjustment',
        summary:
            'Inbound Interco and Outbound Interco show only what was received and moved into stock. A transfer still on its way showed nowhere, although it often explains a Variance. The new column "Pending Interco Transactions" shows those transfers for each item, coming in as a plus and going out as a minus. It is for information only and is not part of the computation.',
        steps: [
            'Open the Inventory Movement Report for a store and a date range.',
            'Read "Pending Interco Transactions" between Variance and Adjustment. Example: 1 Kg of beans approved from GLO to ACS and not received yet shows +1.0000 at ACS and -1.0000 at GLO.',
            'Click the figure to see each transfer behind it, with where it comes from or goes to and what it is waiting for. A click on the reference opens the transfer.',
        ],
        rules: [
            'A transfer counts while it is approved and its item is not in stock yet. Transfers still waiting for approval, and disapproved ones, are not counted.',
            'Coming in, the item counts at the quantity this store received, or at the quantity sent while nothing is recorded yet. Going out, it counts at the quantity sent.',
            'An item waiting for the sending store to confirm a quantity received short or over is still pending.',
            'Pending Interco Transactions is not part of Theoretical SOH, Variance or Final Variance. Once the item is received into stock, it leaves this column and is counted in Inbound or Outbound Interco.',
            'A transfer is placed in the report by its transfer date, the same as Inbound and Outbound Interco.',
            'The column is also in the PDF and the Excel export of the report.',
        ],
        affects: 'Store and office users who read the Inventory Movement Report of a store that sends or receives interco transfers.',
    },
    {
        date: '2026-10-16',
        module: 'Interco Receiving',
        type: 'improved',
        title: '"Final Receive All" moves only the items received as sent. An item received short or over shows WAITING FOR SENDER until the sending store confirms it',
        summary:
            '"Final Receive All" used to move every item at the quantity on its line, whatever the sending store had sent. Now an item is moved only when its received quantity is the same as the quantity sent. An item received short or over is not moved: it goes to the sending store, which either confirms the received quantity or re-sends the item to be recounted. The transfer is locked once every item is in stock.',
        steps: [
            'Open the transfer in Interco Receiving. Attach an image and use the edit button to record the quantity of any item that did not arrive as sent. The edit window shows the quantity sent and warns when yours is different.',
            'Click "Final Receive All". The confirmation says how many items move into stock now and how many go to the sending store.',
            'Items received as sent are taken out of the sending store and added to your stock on hand at once. They show IN STOCK.',
            'An item received short or over shows WAITING FOR SENDER, and the page says it waits for the sending store. It cannot be changed while it waits.',
            'If the sending store clicks "Confirm", the item is moved at the quantity you received. If it clicks "Re-Send", the item comes back to you with its reason. Recount it, correct the quantity if needed, and click "Final Receive All" again.',
            'When every item is in stock, the page shows "Fully received on" with the date, and the transfer is locked.',
        ],
        rules: [
            'An item matches when the quantity received is the same as the quantity sent, to four decimals. Example: 0.7 Kg received of 1 Kg sent does not match, so the item waits for the sending store.',
            'A quantity above what was sent also waits for the sending store, the same as a quantity below it.',
            'An item set to 0 with "Zero All" differs from what was sent, so it also goes to the sending store to confirm that nothing arrived.',
            '"Final Receive All" stays on the page as long as you hold an item that is not in stock yet, so it can be clicked again after a "Re-Send".',
            'While an item waits for the sending store, neither store can do its Month End Count.',
            'Receiving History has two new columns, "Sent" and "Variance". An item moved into stock now shows IN STOCK. An item recorded but not moved yet still shows RECEIVED.',
            'An item the sending store re-sent shows who re-sent it and the reason it gave. An item it confirmed shows "Quantity confirmed by" and the store name.',
            '"Zero All", "Confirm Receive All", "Final Receive All" and the edit button now need the permission "receive interco requests", the same permission "Attach Image" already needed. A user who can only view Interco Receiving can still open the transfer but cannot record or move anything.',
        ],
        affects: 'Store users who receive and send interco transfers, and everyone who reads the stock on hand of the two stores.',
    },
    {
        date: '2026-10-16',
        module: 'Interco Transfer',
        type: 'new',
        title: '"Received Quantity Confirmation" on Interco Transfer: the sending store answers an item received short or over with "Confirm" or "Re-Send"',
        summary:
            'Until now the sending store had no say when the receiving store recorded a different quantity: its stock went down by whatever was recorded. Now an item received short or over waits for the sending store. The transfer page shows it under "Received Quantity Confirmation", with what was sent, what was received and the difference, and the sending store decides.',
        steps: [
            'Open Interco Transfer and choose the status "For Your Confirmation". It lists the transfers your store sent that wait for your answer.',
            'Open the transfer. "Received Quantity Confirmation" lists each item with Sent, Received, Variance, the receiver\'s remarks and when it was sent for confirmation.',
            'Click "Confirm" to accept the quantity received. It is taken out of your stock and added to the receiving store at once.',
            'Or click "Re-Send" to send the item back to the receiving store to recount. You can type a reason, which the receiving store sees.',
            'With more than one item waiting, "Confirm All" and "Re-Send All" answer every item at once.',
        ],
        rules: [
            'Only a user assigned to the sending store who has the permission "receive interco requests" can click "Confirm" or "Re-Send". Others can see the items waiting, without the buttons.',
            'Nothing moves for an item until it is confirmed, or until the receiving store recounts it to the quantity sent.',
            'A re-sent item comes back to you if the receiving store finishes it again with a different quantity.',
            'The confirmation of the last item waiting completes the transfer: it shows RECEIVED and is locked.',
            'My Actions shows the task "Confirm interco received quantity" to the sending store while an item waits.',
        ],
        affects: 'Store users of the store that sends an interco transfer.',
    },
    {
        date: '2026-10-16',
        module: 'Interco Receiving',
        type: 'improved',
        title: 'An approved interco transfer can be received at once. "Store Commits" is no longer required first',
        summary:
            'A transfer could only be received after the sending store committed it in Store Commits. Now it can be received as soon as it is approved, at the approved quantity. The commit in Store Commits is optional: the sending store can still use it to change the quantity it sends, until the receiving store starts receiving.',
        steps: [
            'The transfer is approved in Interco Approval.',
            'It appears right away in Interco Receiving under the In Transit tab, with each item ready to receive at the approved quantity.',
            'The receiving store receives it as usual and clicks "Final Receive All".',
        ],
        rules: [
            'Nothing is taken out of the sending store before the receiving store receives the transfer.',
            'Until the receiving store records a quantity, uses "Zero All", "Confirm Receive All" or "Final Receive All", the sending store can change the quantity in Store Commits, and the receiving store sees the new quantity.',
            'The first of those actions moves the transfer to IN TRANSIT. From then on Store Commits can no longer change it.',
            'A transfer that is still open or was disapproved cannot be received.',
            'My Actions now gives an approved transfer to the receiving store to receive, not to the sending store to commit.',
        ],
        affects: 'Store users who send and receive interco transfers, and approvers of interco requests.',
    },
    {
        date: '2026-10-16',
        module: 'Month End Count',
        type: 'improved',
        title: 'Month End Count now also waits for the sending store\'s answer on an interco item received short or over',
        summary:
            'Month End Count waited only for the receiving store to receive its interco transfers. Now, when an item was received short or over and waits for the sending store to confirm it, the sending store cannot count either. The page shows "interco transfer waiting for your confirmation of the received quantity" with a link to the transfers waiting.',
        rules: [
            'The sending store is held by a transfer dated within the period of the count while any of its items waits for the store\'s "Confirm" or "Re-Send".',
            'The receiving store is held, as before, until the transfer is fully received.',
            'A transfer the sending store has not committed still does not hold its count.',
        ],
        affects: 'Store users who take the Month End Count of a store that sends interco transfers.',
    },
    {
        date: '2026-10-16',
        module: 'Inventory Movement Report',
        type: 'improved',
        title: 'Outbound Interco in the Inventory Movement Report counts only what the receiving store received into stock',
        summary:
            'Outbound Interco counted every transfer a store sent at the requested quantity from the day it was made, also transfers not yet approved, disapproved or not yet received. Now it counts only what actually left the store: the quantity the receiving store received and moved into stock, with "Final Receive All" or the sending store\'s "Confirm". Clicking the figure lists each transfer with the date it was received.',
        rules: [
            'A transfer not yet received, or an item waiting for the sending store\'s confirmation, is not counted in Outbound Interco.',
            'An item received short is counted at the quantity received. Example: 0.7 Kg confirmed of 1 Kg sent counts as 0.7 Kg.',
            'A transfer is still placed in the report by its transfer date.',
            'Theoretical SOH and Variance follow, and so do the Current SOH of the Month End Count template and the Qty Variance / Cost Variance Report, which use the same figures.',
        ],
        affects: 'Store and office users who read the Inventory Movement Report or the count template of a store that sends interco transfers.',
    },
    // ---------------------------------------------------------------- October 9, 2026
    {
        date: '2026-10-09',
        module: 'Store Branches',
        type: 'new',
        title: 'Store Branches now lists "Created At" and "Updated At" for every branch, and a click on either heading sorts the list',
        summary:
            'The list of branches showed the Id, Name, Branch Code, Location Code and Active Status, and the dates of a branch could only be seen by opening it. The list now has two more columns, "Created At" and "Updated At", with the date and time for each branch. Click either heading to sort the whole list by that date, and click it again to turn the order around.',
        steps: [
            'Open Store Branches. The columns "Created At" and "Updated At" are between "Active Status" and "Actions".',
            'Click the heading "Created At" or "Updated At". The list is sorted by that date with the oldest branch first, and an arrow pointing up appears beside the heading.',
            'Click the same heading again. The list is sorted with the newest branch first, and the arrow points down.',
            'Click the other heading to sort by the other date. It starts with the oldest first.',
        ],
        rules: [
            'When you open the page, the list is sorted by "Created At" with the newest branch first, as before. The arrow beside "Created At" points down to show it.',
            'The sort covers every branch, not only the ones on the page you are looking at. It stays when you go to the next page, type in the search box, or click "Active Stores" or "Inactive Stores".',
            '"Created At" is the date and time the branch was created. "Updated At" is the date and time the last change to the branch was saved. A branch that nobody has changed since it was created shows the same date and time in both.',
            'Dates and times are shown in Philippine time.',
            'Only "Created At" and "Updated At" can be sorted by a click. The other columns are not sorted.',
            'On a phone the two dates are shown under each branch. The headings to click are on the wider table.',
        ],
        affects: 'Office users who maintain the list of stores in Store Branches.',
    },
    // ---------------------------------------------------------------- October 8, 2026
    {
        date: '2026-10-08',
        module: 'Month End Count',
        type: 'new',
        title: '"File Incident Report" in Month End Count: a store explains what it still had pending after the count date',
        summary:
            'Month End Count already listed what a store still has to finish before it can count, such as orders not yet received or wastage reports awaiting approval. Now a store that still has any of these after the MEC Scheduled Date has to explain each one in an Incident Report. Until the report is filed, the store cannot download the count template or upload its count, even after the pendings themselves are finished. The filed report opens as a PDF in a new tab.',
        steps: [
            'After the MEC Scheduled Date, the store opens Month End Count. If the branch still has pendings from the period of the count, the page shows "Incident Report required" with the list of pendings.',
            'Click "File Incident Report".',
            'Type the reason for the delay beside each pending. Type the "Action taken". If something is still pending, pick the "Target date to finish what is still pending".',
            'Click "File Incident Report" to save. The page then shows the report number and the link "View Incident Report (PDF)", which opens the report in a new tab for printing.',
            'Finish the pendings that are still open. The count template and "Upload and Process Count" are then available as usual.',
        ],
        rules: [
            'A report is asked for only after the MEC Scheduled Date of a count the branch has not uploaded yet. On or before that date a pending needs no report.',
            'The report is opened when the system finds the pendings: when the store opens Month End Count, tries to download the template or tries to upload the count.',
            'There is one Incident Report for each branch and each count. It lists every pending the system found after the MEC Scheduled Date, also the ones finished before the report was filed. Each shows "still pending" or "finished".',
            'A reason is required for every pending, and "Action taken" is required. The target date is required only while something is still pending, and it cannot be a past date.',
            'Until the report is filed, the branch cannot download the count template and cannot upload its count. The system refuses both, even when all pendings are already finished.',
            'Filing the report does not finish the pendings. The count still waits until they are finished, as before.',
            'A filed report cannot be changed. It shows the IR number, the store, the count, the period covered, when the pendings were found, who filed it and when, the reason for each pending, the action taken and the target date.',
            'Only a user assigned to the branch can file its report and open its PDF. The office can open the report of any store from "Store Progress" in Month End Count Schedules, where a store that has not filed yet shows "Incident Report not filed yet".',
            'The office turns this on or off in Month End Count Schedules, tab "Configuration", with "Require an Incident Report for pendings after the MEC Schedule Date". It is on by default. While it is off, no report is asked for and nothing waits on one.',
            'No approval is needed for a report. Filing it is enough.',
        ],
        affects: 'Store users who take the month end count, and office users who follow it in Month End Count Schedules.',
    },
    {
        date: '2026-10-08',
        module: 'Store Branches',
        type: 'new',
        title: 'Store Branches now shows "Created By", "Updated By", "Created At" and "Updated At" for a branch',
        summary:
            'A branch showed its details but not who made it or who changed it last. The "Edit Store Branch Details" page and the "Store Branch Details" page now show four boxes under the details: "Created By", "Updated By", "Created At" and "Updated At". The "Create New Store Branch" page shows them too, with your name under "Created By".',
        steps: [
            'Open Store Branches and open a branch to edit it or to view it.',
            'Look under the details of the branch. The four boxes show who created the branch, who changed it last, and the date and time of each.',
        ],
        rules: [
            '"Created By" is the user who created the branch. "Updated By" is the user who saved the last change to it.',
            'A branch that nobody has changed since it was created shows the same user and the same date in both.',
            'A name is shown only when the system has a record of who made the change. An older branch can show a dash in place of the name. Its dates are still shown.',
            'On "Create New Store Branch" only "Created By" is filled, with the user who is logged in. The other three show a dash until the branch is saved.',
            'Dates and times are shown in Philippine time.',
            'Nothing is typed in these boxes. The system fills them when a branch is created or updated.',
        ],
        affects: 'Office users who maintain Store Branches.',
    },
    {
        date: '2026-10-08',
        module: 'Month End Count',
        type: 'improved',
        title: '"Upload and Process Count" no longer fails on a very small loose quantity',
        summary:
            'A count sheet was refused with "Upload Failed" and a message starting with "Cannot roll back" when one of its lines had no Bulk Qty and a Loose Qty that is a very small part of the bulk unit, for example 1 Gm of an 18,720 Gm Case. The whole file was refused, so the store could not upload its count at all. Such a count is now uploaded, and "Submit for Level 1 Approval" accepts it too.',
        steps: [
            'Open Month End Count, choose the branch and the completed count sheet, and click "Upload and Process Count". A store whose count sheet was refused can upload the same file again.',
            'Review the count and click "Submit for Level 1 Approval" as usual.',
        ],
        rules: [
            'The total of a line is its Bulk Qty plus its Loose Qty divided by the Conversion, as before.',
            'A total is kept with four decimals. 1 Gm of an 18,720 Gm Case is 0.0000534 Case and is saved as 0.0001 Case.',
            'A total smaller than 0.00005 of the bulk unit is saved as 0.0000.',
            'The Bulk Qty and the Loose Qty are kept on the line with four decimals, as before.',
        ],
        affects: 'Store users who upload the month end count.',
    },
    // ---------------------------------------------------------------- October 6, 2026
    {
        date: '2026-10-06',
        module: 'Inbound Orders',
        type: 'improved',
        title: 'A delivery can no longer be received before its Delivery Date in Inbound Orders',
        summary:
            'A delivery that was due tomorrow could already be received today with "Zero All", "Confirm Receive All" or "Final Receive All". Now nothing can be received before the Delivery Date. Until that day the buttons are not shown, and Receiving History shows the notice "Receiving is not open yet for this delivery" with the date receiving opens.',
        steps: [
            'Open a delivery in Inbound Orders whose Delivery Date is still ahead.',
            'Receiving History shows the notice with the Delivery Date, for example "Wednesday, October 7, 2026 (tomorrow)". No receiving button is shown.',
            'Open the delivery again on its Delivery Date. The notice is gone and the buttons are back, and the delivery is received as usual.',
        ],
        rules: [
            'A delivery can be received on its Delivery Date or on any day after it. It cannot be received before.',
            'Before the Delivery Date, "Zero All", "Add Unlisted Item", "Confirm Receive All", "Final Receive All" and the edit button of each item are not shown, and the system refuses them.',
            'The delivery receipt and the image can already be added before the Delivery Date.',
            'The day is counted in Philippine time.',
            'Quantities that were recorded on such a delivery before this change are kept. They can be changed and finalized from the Delivery Date.',
            'Interco Receiving is not affected by this rule.',
        ],
        affects: 'Store users who receive deliveries in Inbound Orders.',
    },
    {
        date: '2026-10-06',
        module: 'Interco Receiving',
        type: 'new',
        title: '"Final Receive All" on Interco Receiving: the stock moves between the two stores only when it is clicked',
        summary:
            'A transfer had one button, "Confirm Receive", and clicking it moved the stock at once. Interco Receiving now works like Inbound Orders. The button is called "Confirm Receive All" and only confirms the quantities. A new "Final Receive All" button takes the stock out of the sending store, adds it to the receiving store and locks the transfer.',
        steps: [
            'Open Interco Receiving and open the transfer from the IN TRANSIT tab.',
            'Attach an image. Use the edit button to correct the quantity of any item that arrived short.',
            'Click "Confirm Receive All" to confirm the quantities. This step is optional.',
            'Click "Final Receive All". The stock is moved, the transfer shows RECEIVED and it is locked.',
        ],
        rules: [
            'Only "Final Receive All" moves stock. Each item is added to the stock on hand of the receiving store and taken out of the sending store, at the quantity on its line at that moment.',
            '"Confirm Receive All" no longer moves stock. An item whose quantity was not changed is received at its committed quantity.',
            '"Final Receive All" can be clicked without "Confirm Receive All" first.',
            'The transfer stays IN TRANSIT until "Final Receive All" is clicked. It stays under the IN TRANSIT tab until then, and Month End Count keeps showing "interco transfer not yet received" for the receiving store.',
            'A quantity can be changed until "Final Receive All" is clicked, also after "Confirm Receive All". While quantities are recorded but not final, the page shows "Not in stock on hand yet".',
            'After "Final Receive All" nothing on the transfer can be changed. The page shows who finalized it and when.',
            'Both buttons need an image, except when every item of the transfer has 0 received.',
            'In Receiving History an item shows TO RECEIVE until its quantity is recorded or confirmed, and RECEIVED after that.',
            'As before, only a user assigned to the receiving store can receive the transfer.',
            'Transfers received before this change are not affected. Their stock was already moved.',
        ],
        affects: 'Store users who receive interco transfers, and everyone who reads the stock on hand of the two stores.',
    },
    {
        date: '2026-10-06',
        module: 'Interco Receiving',
        type: 'new',
        title: '"Zero All" on Interco Receiving marks a transfer that did not arrive as Unserved, without an image',
        summary:
            'When a transfer did not arrive, the store had to open each item and type 0. Receiving History on Interco Receiving now has a "Zero All" button, the same as Inbound Orders. It sets every item of the transfer to 0 with the remark Unserved, and it does not ask for an image.',
        steps: [
            'Open the transfer in Interco Receiving.',
            'Click "Zero All" and confirm. Every item that is not in stock yet shows 0 received and the remark Unserved.',
            'Click "Final Receive All" to finish and lock the transfer. No image is needed while every item is 0.',
        ],
        rules: [
            '"Zero All" changes only the items that are not in stock yet, including items that already had a quantity recorded.',
            '"Zero All" moves no stock and does not finish the transfer. The transfer stays IN TRANSIT until "Final Receive All" is clicked.',
            'After "Zero All" the quantity of an item can still be changed with the edit button, for example when part of the transfer did arrive. As soon as one item is above 0, an image is required again.',
            '"Zero All" is not shown once the transfer is locked with "Final Receive All".',
            'Receiving History has a new Remarks column, which shows Unserved for these items.',
        ],
        affects: 'Store users who receive interco transfers.',
    },
    {
        date: '2026-10-06',
        module: 'Inbound Orders',
        type: 'improved',
        title: 'Stock on hand is now updated only by "Final Receive All". "Confirm Receive All" no longer adds to stock',
        summary:
            '"Confirm Receive All" used to add the received quantities to stock on hand, and "Final Receive All" added what was left and locked the delivery. Now only "Final Receive All" adds to stock on hand. "Confirm Receive All" confirms the received quantities and marks the delivery RECEIVED, and the stock stays as it is until "Final Receive All" is clicked.',
        steps: [
            'Open the delivery in Inbound Orders, add the delivery receipt and the image, and record the received quantity of each item.',
            'Click "Confirm Receive All" to confirm the quantities. An item that was not filled in is received at its committed quantity. The delivery now shows RECEIVED, with the notice "Not in stock on hand yet".',
            'If something is found afterwards, correct the quantity of the item or use "Add Unlisted Item". Nothing is in stock yet, so every item can still be changed.',
            'Click "Final Receive All". The received quantities are added to stock on hand and the delivery is locked.',
        ],
        rules: [
            'Saving the quantity of one item, "Add Unlisted Item", "Zero All" and "Confirm Receive All" do not change stock on hand.',
            'Only "Final Receive All" adds the received quantities to stock on hand. Each item is added at the quantity on its line at that moment.',
            '"Final Receive All" can be clicked without "Confirm Receive All" first. An item that was not filled in is then received at its committed quantity.',
            'The "Confirm Receive All" button is no longer shown once every item is confirmed. A quantity corrected or an item added after that needs no second confirmation.',
            'After "Final Receive All" no item can be added, edited or received on the delivery, as before.',
            'Both buttons still need a delivery receipt and an image, except when every item of the delivery has 0 received.',
            'A delivery that is confirmed but not yet finalized is not in stock. It is not counted as received in the Inventory Movement Report, the Delivery Report and the Actual Cost / COGS Report until "Final Receive All" is clicked.',
            'Adoption Rate Tracking counts a delivery as logged only after "Final Receive All". The date it reads is the date the quantity was recorded, not the date "Final Receive All" was clicked.',
            'Month End Count holds back the template and the upload of a store while a delivery in the period has confirmed quantities that are not finalized. The notice now reads, for example, "NNFIL-00329 has 3 items waiting for Final Receive All".',
            'Items that "Confirm Receive All" already added to stock before this change stay in stock. "Final Receive All" does not add them a second time.',
        ],
        affects: 'Store users who receive deliveries in Inbound Orders, and everyone who reads stock on hand and the reports that depend on it.',
    },
    {
        date: '2026-10-06',
        module: 'Inbound Orders',
        type: 'new',
        title: 'New "For Final Receive All" tab in Inbound Orders lists the deliveries whose received quantities are not in stock yet',
        summary:
            'Stock on hand is now updated only by "Final Receive All", so a delivery that was received but never finalized leaves its items out of stock. Inbound Orders has a new tab, FOR FINAL RECEIVE ALL, that lists exactly those deliveries, with the number of them on the tab.',
        steps: [
            'Open Inbound Orders and click the "FOR FINAL RECEIVE ALL" tab.',
            'Open a delivery from the list and check its received quantities.',
            'Click "Final Receive All". The quantities are added to stock on hand, the delivery is locked and it leaves the tab.',
        ],
        rules: [
            'A delivery is listed when it is not yet locked with "Final Receive All" and at least one of its items has a received quantity recorded that is not in stock on hand yet.',
            'A delivery set to 0 with "Zero All" is listed too, because it still has to be finished with "Final Receive All".',
            'A delivery that nobody has started to receive is not listed. It is under the COMMITED tab.',
            'A delivery whose items were all added to stock by "Confirm Receive All" before this change is not listed, because nothing on it is waiting.',
            'The tab does not replace the other tabs. A listed delivery is also under RECEIVED, PARTIAL RECEIVED or COMMITED, and the number on the tab is not added to ALL.',
            'In every tab, a delivery that is waiting shows the words "For Final Receive All" under its Receiving Status.',
            'Search, Filters and Export to Excel work on the tab the same way as on the other tabs.',
            'As before, a user sees only the deliveries of the stores assigned to that user.',
        ],
        affects: 'Store users who receive deliveries, and inventory and finance users who follow up deliveries that are not in stock yet.',
    },
    {
        date: '2026-10-06',
        module: 'Inventory Movement Report',
        type: 'new',
        title: 'New "Adjustment" and "Final Variance" columns in the Inventory Movement Report, with a reason for every adjustment',
        summary:
            'A Variance in the Inventory Movement Report could not be explained on the report itself. Two columns now follow Variance under Final Balance. Adjustment holds a quantity entered against the Variance together with the reason for it. Final Variance shows what is left of the Variance after the adjustment.',
        steps: [
            'Open Inventory Movement Report, choose the Branch and the dates, and click Search.',
            'Click the underlined figure under Adjustment on the line of the item.',
            'Type the Adjustment. Use a minus sign to take away from the Variance. For example, a Variance of 0.1000 and an Adjustment of -0.1000 give a Final Variance of 0.0000.',
            'Type the Reason. The popup shows the Variance, the Adjustment and the Final Variance before anything is saved.',
            'Click "Save Adjustment". The report shows the adjustment with its reason under it, and the new Final Variance, right away.',
        ],
        rules: [
            'Final Variance is Variance plus Adjustment.',
            'A reason is required every time an adjustment is saved. It may not be longer than 500 characters.',
            'The Adjustment is in the unit shown in the UOM column of the item.',
            'There is one adjustment for each item, in each store, in each month. The month is the month of the To Date, the same month whose count the report shows as Actual MEC. A report from October 1 to October 6 and a report from October 1 to October 31 show the same adjustment.',
            'Saving again for the same item, store and month replaces the earlier adjustment and its reason.',
            'An adjustment cannot be removed. To take one back, save an Adjustment of 0 with the reason.',
            'An adjustment only explains the Variance on this report. It does not change the stock on hand, the Theoretical SOH, the Actual MEC or any other report. To correct the stock, use SOH Adjustment.',
            'Only a user whose role has the new permission "adjust inventory movement variance" can enter an adjustment, and only for a store assigned to that user. The Admin role has it. Other roles are given it in Roles, under Inventory Movement Report.',
            'A user without the permission sees both columns and can click an adjustment to read its reason, who saved it and when.',
            'Export PDF and Export Excel include Adjustment and Final Variance. The Excel file has the reason in its own column, Adjustment Reason. The PDF prints the reason under the figure.',
            'The Adjustment and Final Variance columns can be sorted like the other columns.',
        ],
        affects: 'Finance, inventory analysts and area managers who read the report and explain its variances.',
    },
    {
        date: '2026-10-06',
        module: 'Inventory Movement Report',
        type: 'improved',
        title: 'The Inventory Movement Report table fits the screen, so the Final Balance columns show without scrolling to the right',
        summary:
            'The table of the Inventory Movement Report was wider than the screen. Theoretical SOH, Actual MEC and Variance under Final Balance could only be read after scrolling to the right. The columns are now narrower, so every column shows at once on a full HD monitor (1920 wide) with the browser at 100% zoom.',
        rules: [
            'Every column has less empty space on its left and right.',
            'Supplier and Item Description are narrower. A long supplier name or description continues on a second line.',
            'The line marked Sub-Prep under a Wastage Qty and the supplies type under Supplies Used continue on a second line instead of widening their columns.',
            'No figure, column or formula changed. The Export PDF and Export Excel files are the same as before.',
            'On a smaller screen, or when the browser is zoomed in, the table can still be wider than the screen and scroll to the right.',
        ],
        affects: 'Finance, inventory analysts and area managers who read the report.',
    },
    // ---------------------------------------------------------------- October 5, 2026
    {
        date: '2026-10-05',
        module: 'Month End Count',
        type: 'improved',
        title: 'Month End Count names the delivery that has items waiting for "Confirm Receive All" and opens it directly',
        summary:
            'The notice said "1 delivery with items waiting for Confirm Receive All" and opened the Inbound Orders list. That delivery shows RECEIVED there like every other, so it could not be found. The notice now names each delivery by its Order # and the link opens that delivery. An item that already has a confirmed receipt on the same delivery no longer holds the count back.',
        steps: [
            'Open Month End Count and select the branch.',
            'The notice lists each delivery on its own line, for example "NNFIL-00329 has 1 item waiting for Confirm Receive All".',
            'Click the line. That delivery opens in Inbound Orders.',
            'The "Confirm Receive All" button is shown on it. In Receiving History, the item that is waiting is the one that still has the edit button.',
            'Click "Confirm Receive All" or "Final Receive All". The item is added to stock and the line leaves the notice.',
        ],
        rules: [
            'The Receiving Status in the Inbound Orders list describes the whole delivery. A delivery stays RECEIVED when an item is added to it afterwards, which is why the list could not show which delivery was meant.',
            'A delivery is listed only when an item on it has a received quantity above 0 and no confirmed receipt at all on that delivery, so the item is not in stock yet.',
            'An item that already has a confirmed receipt on the delivery does not hold the count back, even if another line of the same item is still not confirmed.',
            'As before, an item with 0 received and a delivery locked with "Final Receive All" do not hold the count back.',
        ],
        affects: 'Store users who take the count and receive deliveries in Inbound Orders.',
    },
    {
        date: '2026-10-05',
        module: 'Inventory Movement Report',
        type: 'new',
        title: 'An "Export Excel" button in the transactions popup of the Inventory Movement Report downloads the whole list',
        summary:
            'Clicking an underlined figure in the Inventory Movement Report opens a popup that lists the transactions behind it, but that list could only be read on screen, one page of 25 lines at a time. The popup now has an Export Excel button that downloads the whole list as an Excel file.',
        steps: [
            'Open Inventory Movement Report, choose the Branch and the dates, and click Search.',
            'Click an underlined figure, for example a Wastage Qty, to open its popup.',
            'Click "Export Excel" beside the Total in the popup.',
            'The file opens with the same columns as the popup: the date, Ref No., Details, Qty, UOM and the quantity in the unit of the report.',
        ],
        rules: [
            'The file holds every line of the figure, not only the page of 25 lines the popup is showing.',
            'The last row is the total of all lines. It is the same figure that was clicked in the report.',
            'The top of the file shows the column and the item, the store, the dates, the total, and who downloaded it and when.',
            'Each Ref No. in the file is a link that opens that transaction, as in the popup.',
            'Every quantity is a number with four decimals, as on the report, so it can be sorted and added up in Excel.',
            'A line whose unit cannot be converted to the unit of the report shows Excluded and is not in the total, as in the popup.',
            'For Supplies Used the file also shows how the figure was worked out.',
            'Export Excel is shown only when the popup has something to list.',
            'The button is there for all nine figures that can be clicked: Ordered, Committed, Received, Beg Bal Qty, Sales Qty, Wastage Qty, Supplies Used, Inbound Interco and Outbound Interco.',
            'Only a user who can open the Inventory Movement Report can download the file, and only for a store assigned to that user.',
        ],
        affects: 'Finance, inventory analysts and area managers who read the report.',
    },
    {
        date: '2026-10-05',
        module: 'Month End Count',
        type: 'improved',
        title: 'Month End Count no longer lists "a receipt awaiting approval": a received delivery holds the count back only while it has items waiting for "Confirm Receive All"',
        summary:
            'The notices that hold back the template and the upload listed "delivery with a receipt awaiting approval" and linked to Receiving Approvals, although nobody approves a delivery received in Inbound Orders. The store finishes it there with Confirm Receive All or Final Receive All. The line now reads "delivery with items waiting for Confirm Receive All", it links to Inbound Orders, and it is shown only when the store can still act on it.',
        steps: [
            'Open Month End Count and select the branch.',
            'When the notice lists "1 delivery with items waiting for Confirm Receive All", click it to open Inbound Orders.',
            'Open the delivery and click "Confirm Receive All" or "Final Receive All". The items are added to stock and the line leaves the notice.',
        ],
        rules: [
            'No approval is needed for a delivery received in Inbound Orders, and Month End Count no longer points to Receiving Approvals.',
            'A delivery is listed when its Receiving Status is RECEIVED but an item on it has a received quantity that was recorded and not yet confirmed. Example: an item added with "Add Unlisted Item" after the delivery was already confirmed.',
            'Until that item is confirmed it is not in stock, so the Current SOH on the template would not include it.',
            'An item with 0 received, such as one marked Unserved, does not hold the count back.',
            'A delivery that was locked with "Final Receive All" does not hold the count back.',
            'An item that still shows TO RECEIVE on a delivery whose Receiving Status is already RECEIVED does not hold the count back.',
            'A delivery that is not yet received, or not yet fully received, still holds the count back as before.',
        ],
        affects: 'Store users who take the count and receive deliveries in Inbound Orders.',
    },
    {
        date: '2026-10-05',
        module: 'Month End Count',
        type: 'improved',
        title: 'A count is held back only by unfinished transactions up to its MEC Schedule Date, and the template "Current SOH" stops at that date too',
        summary:
            'The check for unfinished transactions ran from the 1st of the month being counted up to today. The September count is taken in October, so October orders that were still waiting for approval or for their delivery held back the September template and upload, although they belong to the October count. The check now stops at the MEC Schedule Date of the count, and the Current SOH on the template covers the same dates.',
        steps: [
            'The store opens Month End Count and selects its branch.',
            'The system reviews the store\'s transactions from the 1st of the month being counted up to the MEC Schedule Date of that count. Example: for the September 2026 count with MEC Schedule Date September 30, 2026, it reviews September 1 to September 30, 2026.',
            'If anything in those dates is unfinished, the notices "The template is not available yet." and "Uploading the September 2026 count is not available yet for this branch." list it, together with the dates that were checked.',
            'If nothing in those dates is unfinished, "Download Count Template" and "Upload and Process Count" are available, even while later orders are still open.',
        ],
        rules: [
            'Only transactions dated from the 1st of the month being counted up to the MEC Schedule Date of the count can hold back the template and the upload.',
            'An order is dated by its Delivery Date. A wastage record is dated by the day it was created.',
            'When the MEC Schedule Date falls in the following month, the check stops at the last day of the month being counted. Example: a March count with MEC Schedule Date April 5 is checked from March 1 to March 31.',
            'While the MEC Schedule Date is still ahead, the check runs up to today.',
            'The Current SOH on the template is the theoretical stock over the same dates, so transactions after the MEC Schedule Date no longer change it. These are the same dates the Qty Variance / Cost Variance Report uses for that count.',
            'What holds a store back is unchanged: an order not yet received, a received delivery with items waiting for Confirm Receive All, an incoming interco transfer not yet received, a wastage record not yet approved at Level 2, and the previous month\'s count not yet approved at Level 2.',
            'The upload window and its deadline still apply.',
        ],
        affects: 'Store users who take the count, and the approvers who follow up late stores.',
    },
    {
        date: '2026-10-05',
        module: 'Inbound Orders (Receiving)',
        type: 'new',
        title: 'A "Zero All" button in Inbound Orders marks a delivery that did not arrive as Unserved in one click, without a delivery receipt or an image',
        summary:
            'When a delivery did not arrive, the store had to open each item, type 0 and save it, and could not even do that before adding a delivery receipt and an image, which do not exist for a delivery that never came. Receiving History now has a Zero All button, shown first, before Add Unlisted Item, Confirm Receive All and Final Receive All. It sets every item that is not yet confirmed to 0 with the remark Unserved, and it does not ask for a delivery receipt or an image.',
        steps: [
            'Open Inbound Orders and open the order.',
            'In Receiving History click "Zero All". A message shows how many items will be set to 0. Click "Zero All" in the message to continue.',
            'Every item that is not yet confirmed now shows 0 under Received, the status RECEIVED and the remark Unserved.',
            'Click "Confirm Receive All", or click "Final Receive All" to finish and lock the delivery. While every item of the order is 0, both can be clicked without a delivery receipt and an image.',
        ],
        rules: [
            'Zero All can be clicked without a delivery receipt and without an image attachment.',
            'Zero All changes only the items that are not yet confirmed. An item that was already confirmed with Confirm Receive All keeps its quantity and its remark.',
            'An item that already has a received quantity typed in, but is not confirmed yet, is also set to 0. The message says how many of these there are before anything is changed.',
            'Zero All does not finish the delivery and adds nothing to stock. The delivery is finished with Confirm Receive All or Final Receive All, as before.',
            'Confirm Receive All and Final Receive All need no delivery receipt and no image only while every item of the order has 0 received. As soon as one item has a quantity above 0, both are required again.',
            'An item that still shows TO RECEIVE counts as having its committed quantity, so it has to be set to 0 before the order can be confirmed without a delivery receipt and an image.',
            'Changing one item with the edit button and Add Unlisted Item still need a delivery receipt and an image.',
            'Zero All is shown only while at least one item is not yet confirmed, and only to users with the "receive orders" permission.',
            'Zero All is no longer shown once the delivery is locked with Final Receive All.',
        ],
        affects: 'Store users who receive deliveries in Inbound Orders.',
    },
    {
        date: '2026-10-05',
        module: 'Mass Orders Approval',
        type: 'improved',
        title: 'Approve and Reject in Mass Orders Approval are no longer offered on an order that is already committed, received or rejected',
        summary:
            'Approve and Reject were shown on every order in Mass Orders Approval, including orders the store had already received. Approving a received order again changed its Order Status back to APPROVED or COMMITTED, and on a CPO order it added a second set of TO RECEIVE lines in Inbound Orders (Receiving) that nobody could receive once the delivery was locked with Final Receive All. Now an order can only be approved or rejected while it is still waiting, and the page says why when it no longer can.',
        steps: [
            'Open Mass Orders Approval and click the eye icon of an order.',
            'When the order can still be decided, the Approved quantities can be changed and the Reject and Approve buttons are shown, as before.',
            'When it cannot, the Reject and Approve buttons are not shown, the Approved quantities are locked, and a note says why. Example: "Order NNEVI-00104 already has received items, so it can no longer be approved or rejected."',
        ],
        rules: [
            'An order can be approved or rejected while its Order Status is PENDING.',
            'An order whose Order Status is APPROVED can be approved again, for example to correct the Approved quantities, or rejected, as long as nothing on it has been committed or received.',
            'An order whose Order Status is PARTIAL_COMMITTED, COMMITTED, RECEIVED, INCOMPLETE or REJECTED can no longer be approved or rejected.',
            'An order with at least one received item can no longer be approved or rejected, even when the store has not clicked Confirm Receive All yet.',
            'An order whose delivery was locked with Final Receive All can no longer be approved or rejected.',
            'A CPO order is committed as soon as it is approved, so it can be approved only once.',
            'The system checks the same rules again when Approve or Reject is clicked. If the order was committed or received while the page was open, nothing is changed and the reason is shown.',
        ],
        affects: 'Approvers who use Mass Orders Approval, and store users who receive deliveries in Inbound Orders (Receiving).',
    },
    {
        date: '2026-10-05',
        module: 'Month End Count',
        type: 'improved',
        title: 'Dates inside a month end count that has its final approval can no longer be picked in Mass Orders, DTS Mass Orders, Wastage Record and Store Transactions',
        summary:
            'After the month end count of a store was approved in MEC Approval 2nd Level, a transaction could still be dated inside the month that was counted, which changed figures that were already signed off. Now the dates up to the MEC Scheduled Date of that count are closed for that store. The date pickers no longer offer them, and the system refuses them when the form is saved.',
        steps: [
            'The store uploads its month end count. It is approved in MEC Approval 1st Level and then in MEC Approval 2nd Level.',
            'From that final approval on, the dates up to the MEC Scheduled Date of the count are closed for that store.',
            'In Wastage Record, pick the Store Branch. The Wastage Date starts on the day after the last closed date, and a note under it says which dates are closed.',
            'In Mass Orders, click "Create New Mass Order" and pick the Ordering Template. In the Delivery Date calendar the closed dates are struck through and cannot be clicked.',
            'In DTS Mass Orders, click "Create DTS Mass Order". The closed dates cannot be picked in Date From and Date To, and on the order sheet the quantity of a store is locked on its closed dates.',
        ],
        rules: [
            'Only a count that is approved in MEC Approval 2nd Level closes dates. A count that is uploaded, waiting for Level 1, waiting for Level 2 or returned to the store closes nothing.',
            'The closed dates end on the MEC Scheduled Date of the count. Example: the September 2026 count of Glorietta 4 is scheduled on Sep 30, 2026. After its final approval Glorietta 4 cannot use Sep 30, 2026 or any earlier date, and Oct 1, 2026 is the first date it can use.',
            'When the MEC Scheduled Date falls in the following month, the closed dates end on the last day of the month counted. A March count scheduled on Apr 5 closes up to Mar 31.',
            'When the count is scheduled before the month ends, the days after it stay open. A count scheduled on Oct 29 closes up to Oct 29, so Oct 30 and Oct 31 can still be used.',
            'The rule is per store. A store whose count does not have its final approval yet keeps all its dates.',
            'Wastage Record: on Create Wastage Record, the Wastage Date cannot be a closed date of the Store Branch. A closed date that is typed in is marked in red and the record is not saved.',
            'Mass Orders: a Delivery Date is struck through when it is closed for all the stores assigned to the user. When it is closed for only some of them, those stores are left out of the template that is downloaded and are skipped on upload with the reason, and the other stores are still ordered.',
            'Mass Orders: when an order is edited, its Order Date cannot be moved to a closed date of its store, and a store that is closed for the date is not offered under Store Branch. An order that already has a closed date keeps it.',
            'DTS Mass Orders: a date that is closed for all the stores assigned to the user is not offered. A quantity entered for a store on one of its closed dates is refused. A quantity the batch already has on such a date can still be saved again when the batch is edited.',
            'Store Transactions: a sale cannot be saved on a closed date of its store, and a correction cannot move a sale to one. Sales that are posted from the POS or imported from a file are not checked.',
            'Inbound Orders stamps a delivery with the date and time it is received, so it has no date to pick.',
            'The message names the store and the last closed date, for example "The month end count of Glorietta 4 has its final approval, so dates on or before Sep 30, 2026 are closed for it. Choose a later date."',
            'A closed date cannot be opened with an exception request.',
        ],
        affects: 'Store users and encoders who place orders, record wastage or encode sales, and the approvers of the month end count.',
    },
    {
        date: '2026-10-05',
        module: 'Inventory Movement Report',
        type: 'new',
        title: 'Click a figure in the Inventory Movement Report to see the transactions behind it, each with a Ref No. that opens the transaction',
        summary:
            'The report showed one total per column and there was no way to see what made it up. The figures under Ordered, Committed, Received, Beg Bal Qty, Sales Qty, Wastage Qty, Supplies Used, Inbound Interco and Outbound Interco are now underlined. Clicking one opens a list of the transactions behind it, and the Ref No. of each line opens that transaction in a new tab.',
        steps: [
            'Open the Inventory Movement Report and choose the Branch and the dates.',
            'Click an underlined figure on the row of an item.',
            'The popup shows the store, the dates and the total, then one line for each transaction: its date, Ref No., details, quantity, UOM and the quantity in the UoM of the report.',
            'Click a Ref No. to open that transaction in a new tab.',
            'When there are more than 25 lines, use "Previous" and "Next". The total at the bottom is for all the lines.',
        ],
        rules: [
            'The lines always add up to the figure that was clicked. A line in another unit shows its own quantity and the quantity converted to the UoM of the report.',
            'Ordered and Committed list the orders of the period by Order Date. The Ref No. is the order number and opens the order in Mass Orders, or in DTS Mass Orders for a DTS order.',
            'Received lists each approved delivery of those orders, with the date it was received. The Ref No. opens the order in Inbound Orders.',
            'Sales Qty lists one line for each receipt and product sold, with the quantity of the item that its BOM uses. The Ref No. is the receipt number and opens the store transaction.',
            'Wastage Qty lists each wastage record that is Approved Level 2. A line that came from a wasted Sub-Prep says so and names the Sub-Prep. The Ref No. is the wastage number.',
            'Beg Bal Qty lists the lines of the month end count of the month before. The Ref No. opens that count.',
            'Inbound Interco and Outbound Interco list the transfers. The Ref No. is the interco number.',
            'Supplies Used has no transactions. The popup shows how it was worked out: the stock the books expect, less the Actual MEC. Its Ref No. opens the month end count.',
            'A line in a unit that has no conversion in the SAP Masterlist is marked "Excluded" and is not in the total, the same as on the report.',
            'A page opened from a Ref No. still needs its own permission. A user who cannot view that page is told so there.',
            'Only the stores assigned to the user can be opened.',
        ],
        affects: 'Finance and inventory analysts, and stores that review their month end variance.',
    },
    {
        date: '2026-10-05',
        module: 'Reports',
        type: 'improved',
        title: 'Numbers on the reports are now shown with 4 decimals, on the page, in the Excel export and in the PDF export',
        summary:
            'Each report printed its numbers differently. One showed 2 decimals, another showed none, and the same figure could look different on the page and in its export. The Qty Variance / Cost Variance Report, Inventory Movement Report, PMIX Report, Wastage Report, Delivery Report, Actual Cost / COGS Report and Interco Report now print every number with 4 decimals, whatever the value.',
        rules: [
            'Every quantity, cost, amount and percentage is shown with exactly 4 decimals. 5 is shown as 5.0000 and 0.1 as 0.1000.',
            'A value with more than 4 decimals is rounded to 4 for display. 0.036125 is shown as 0.0361.',
            'Amounts keep the peso sign on the page, such as ₱1,800.0000.',
            'A count of records or items, and a rank, stays a whole number.',
            'In the Excel exports the cells are real numbers that can be added up. Excel shows them with 4 decimals and keeps the full value behind them.',
            'A zero is now written in the Excel exports as 0.0000. It used to be left as an empty cell in most of them.',
            'In the Excel export of the Qty Variance / Cost Variance Report the figures used to be text with 2 decimals. They are now numbers.',
            'In the Excel export of the Wastage Report the first two lines had no number format. Every line now has it.',
            'On the Interco Report page, Committed Qty and Received Qty are now formatted as well.',
            'Only the Inventory Movement Report has "Export PDF". It prints 4 decimals too.',
            'The figures themselves are not changed. Only the way they are printed is.',
        ],
        affects: 'Everyone who reads or exports these reports.',
    },
    {
        date: '2026-10-05',
        module: 'Inventory Movement Report',
        type: 'improved',
        title: 'Wastage Qty in the Inventory Movement Report now marks the part that came from a wasted Sub-Prep',
        summary:
            'When a Sub-Prep was wasted, the Wastage Qty of its raw materials looked the same as wastage recorded for the item itself. A line marked "Sub-Prep" now appears under the Wastage Qty, with the quantity that came from the Sub-Prep and its name.',
        rules: [
            'The line shows the quantity in the UoM of the row and the name of the Sub-Prep, such as "Sub-Prep 0.10 from Chocolate Mix".',
            'Pointing at the line shows how much of the Sub-Prep was wasted and what its BOM charges to the item, such as 1 ml of SP-0001 Chocolate Mix.',
            'When the item was also wasted on its own, the Wastage Qty is the total of both. The Sub-Prep line shows only the part from the Sub-Prep.',
            'An item used by more than one wasted Sub-Prep has one line for each.',
            'An item with no wasted Sub-Prep in the period has no such line.',
            'In "Export Excel" the Wastage Qty cell of such an item is shaded and has a note that names the Sub-Prep. In "Export PDF" a small line under the figure does the same.',
            'The figures themselves are not changed. Only the marking is new.',
        ],
        affects: 'Finance and inventory analysts, and stores that review their month end variance.',
    },
    {
        date: '2026-10-05',
        module: 'SOH Adjustment',
        type: 'improved',
        title: 'SOH Adjustment now lists the items of the store, with an "Adjust" button to correct the stock on hand',
        summary:
            'SOH Adjustment showed an empty list and its search gave an error. It could only show adjustments uploaded from Stock Management, and none could be approved. The page now lists every item of the store with its SOH Quantity, and the stock on hand of an item is corrected from the page itself.',
        steps: [
            'Open SOH Adjustment and choose the store.',
            'Search the item by its code or name.',
            'Click "Adjust" on the row of the item, in the UOM it was counted in.',
            'Type the quantity that was counted in "New SOH" and the reason in "Remarks". The dialog shows the adjustment, such as "+5 Bag".',
            'Click "Send for Approval". The row then shows "Waiting for approval" with the adjustment.',
            'An approver opens the "Waiting for Approval" tab and approves or rejects it.',
        ],
        rules: [
            'The list shows every item of the SAP Masterlist once for each of its UOM, with the SOH Quantity of the store in that UOM.',
            'New SOH is typed in the UOM of the row and cannot be below 0. 500 Gm counted for an item kept in a 1,000 Gm Bag is an adjustment to 0.5 Bag.',
            'Remarks is required, up to 255 characters.',
            'A New SOH that is the same as the current SOH is refused.',
            'The stock on hand does not change until the adjustment is approved.',
            'Only one adjustment can wait for approval for an item at a store. Another one cannot be sent until the first is approved or rejected.',
            'What is kept is the difference between the New SOH and the SOH at the time it was sent. That difference is what is added or deducted on approval, so stock received or sold in between is not lost.',
            'A user sees and adjusts only the stores assigned to them.',
            'The "Adjust" button needs the "create soh adjustment" permission.',
        ],
        affects: 'Store and inventory users who correct stock on hand.',
    },
    {
        date: '2026-10-05',
        module: 'SOH Adjustment',
        type: 'new',
        title: '"Waiting for Approval" tab in SOH Adjustment, with "Approve" and "Reject", and a new "approve soh adjustment" permission',
        summary:
            'There was no working way to approve an SOH adjustment, and the permission the page asked for did not exist. The "Waiting for Approval" tab now lists the adjustments of the store that have not been decided, and an approver approves or rejects each one.',
        steps: [
            'Open SOH Adjustment, choose the store and click "Waiting for Approval". The number on the tab is how many are waiting.',
            'Check the Current SOH, the Adjustment, the SOH After and the Remarks of each row.',
            'Click "Approve" or "Reject" on a row and confirm.',
            'To decide several at once, tick them and click "Approve All Selected Items" or "Reject Selected".',
        ],
        rules: [
            '"Approve" and "Reject" need the "approve soh adjustment" permission. It is listed under SOH Adjustment when a role is edited. The admin role has it. Other roles must be given it.',
            'Approving adds or deducts the adjustment from the stock on hand at once, dated the day it is approved.',
            'Rejecting changes no stock. The item can then be adjusted again.',
            'The stock history of the item shows the reason, the New SOH that was typed, who sent the adjustment and who approved it.',
            'A rejected adjustment is kept on record and is not counted in any stock on hand.',
            'An adjustment that was already approved or rejected cannot be decided a second time.',
        ],
        affects: 'Users who approve stock corrections, and admins who set up roles.',
    },
    {
        date: '2026-10-05',
        module: 'Stock Management',
        type: 'improved',
        title: 'The "SOH Update" file of "Update Stock" in Stock Management now lists the items of the SAP Masterlist',
        summary:
            'The SOH Update file was empty, because it still read a product list that is no longer used, and an uploaded file could not be approved. The file now lists the active items of the SAP Masterlist, and every row uploaded with a variance becomes an SOH adjustment waiting for approval in SOH Adjustment.',
        rules: [
            'The file has the columns ID, Item Code, Item Description, UOM, Variance and Remarks, with one row for each UOM of an item.',
            'Variance is the quantity to add or deduct in the UOM of the row. A positive number adds stock and a negative number deducts it.',
            'A row with a Variance of 0 or with no Variance is skipped.',
            'The ID and the Item Code of a row must belong to the same item. A row from an old file is refused, and the message gives its row number.',
            'An item that already has an adjustment waiting for approval at the store is refused.',
            'Nothing changes in the stock on hand until each adjustment is approved in SOH Adjustment.',
        ],
        affects: 'Users who upload stock corrections in Stock Management.',
    },
    {
        date: '2026-10-05',
        module: 'Wastage Record',
        type: 'new',
        title: 'A Sub-Prep can now be added as itself in Search Items on Create Wastage Record and Edit Wastage Record',
        summary:
            'A mix or sauce that the store prepares could only be recorded as wastage by adding each of its raw materials one by one. A POS item whose Category is Sub-Prep is now added as itself, in its own UOM, and is valued at its Cost in Supplier Items. Searching it shows only the Sub-Prep, and its raw materials are deducted for it when the wastage is approved.',
        steps: [
            'On Create Wastage Record or Edit Wastage Record, choose the Store Branch.',
            'In Search Items, type the POS Code or the name of the Sub-Prep.',
            'Under the heading "Sub-Prep", click the row of the Sub-Prep and then click "Add Items" on Create Wastage Record or "Add Item" on Edit Wastage Record.',
            'Enter the quantity that was wasted in the UOM of the Sub-Prep, choose the reason and attach the evidence.',
            'Click "Save Wastage Record", or "Update Wastage Record" when editing.',
        ],
        rules: [
            'Only a POS item whose Category in the POS Masterlist is Sub-Prep can be added as itself. Any other product still lists its ingredients to add.',
            'The Sub-Prep must be Active and must have a UOM in the POS Masterlist. Without a UOM the list says "No UOM in the POS Masterlist" and the Sub-Prep cannot be added.',
            'The Cost of the line is the Cost of the Sub-Prep in Supplier Items: the line whose Item Code is the POS Code of the Sub-Prep and whose Unit is its UOM. A Sub-Prep in ml that Supplier Items prices at 0.53 per Ml costs 0.53 per ml. The SRP is not used, because it is a selling price.',
            'Only an Active line of Supplier Items with a Cost above 0 is used. The Unit is matched without regard to capital letters.',
            'When Supplier Items prices the Sub-Prep only in another unit and the SAP Masterlist has a conversion between the two units, the Cost is converted. 106.74 per Batch of 200 Ml is about 0.5337 per Ml.',
            'A Sub-Prep that Supplier Items does not price has a Cost of 0.',
            'The Cost is taken on the day the line is added. A line already on a wastage record keeps the Cost it was added with.',
            'The BOM Qty of each raw material is the quantity used by one unit of the Sub-Prep, the same way it is read for a sale. 5 ml of a Sub-Prep with 100 Gm of sugar in its BOM used 500 Gm of sugar.',
            'Searching a Sub-Prep shows only the Sub-Prep. Its raw materials are not listed under it. To waste a raw material on its own, search it by its Item Code or Item Description.',
            'A Sub-Prep cannot be added while one of its raw materials has a Stock of 0 or below. The list says "Out of stock:" followed by the raw material.',
            '"Enough for 9.94 ml" is how much of the Sub-Prep the stock of its raw materials covers. It is the lowest figure among the raw materials.',
            'A Sub-Prep whose BOM unit has no conversion in the SAP Masterlist cannot be added, because its raw material could not be deducted.',
            'A Sub-Prep can be in the cart once. Change its quantity there.',
        ],
        affects: 'Store users who record wastage.',
    },
    {
        date: '2026-10-05',
        module: 'Wastage Approval 1st Level and 2nd Level',
        type: 'improved',
        title: 'Approving a wasted Sub-Prep deducts its raw materials from the stock of the store',
        summary:
            'A Sub-Prep has no stock of its own. When a wastage record with a Sub-Prep reaches its final approval, the system now deducts the raw materials in the BOM of the Sub-Prep from the stock of the store.',
        rules: [
            'Stock is deducted at the final approval, the same as for any other item. That is the 2nd Level, or the 1st Level when only one level is used.',
            'For every unit approved, the BOM Qty of each raw material is deducted, converted to the unit the stock of that raw material is kept in. 5 ml approved of a Sub-Prep with 100 Gm of sugar in its BOM deducts 500 Gm of sugar.',
            'The approver can still change the quantity of the Sub-Prep before approving. The raw materials follow the approved quantity.',
            'The Negative Stock on Approval setting in Wastage Settings applies to each raw material. The confirmation lists the raw materials that would go below zero.',
            'A Sub-Prep recorded with the reason Scrap deducts no stock, the same as any other item recorded as Scrap.',
            'The approval is refused when the Sub-Prep has no BOM, or when a BOM unit has no conversion in the SAP Masterlist. The message names the item.',
            'The stock history of each raw material shows the deduction with the wastage number.',
        ],
        affects: 'Wastage approvers and anyone who reviews stock on hand.',
    },
    {
        date: '2026-10-05',
        module: 'Inventory Movement Report',
        type: 'improved',
        title: 'Wastage of a Sub-Prep is now counted under its raw materials in the Inventory Movement Report',
        summary:
            'A wasted Sub-Prep is not an item in the SAP Masterlist, so it would have appeared nowhere in the report and the raw materials it used would have shown as a variance at month end. The Wastage column of each raw material now includes what the wasted Sub-Prep used, so Theoretical SOH and Variance are charged to the right raw materials.',
        rules: [
            'The Wastage of a raw material is the wastage recorded for the item itself, plus the BOM Qty of that raw material for every unit of a Sub-Prep that was wasted.',
            'Only wastage that is Approved Level 2 is counted, the same as before.',
            'The quantity is converted to the UoM shown for the raw material. 500 Gm of an item kept in a 1,000 Gm Bag is shown as 0.5 Bag.',
            'A BOM unit that has no conversion in the SAP Masterlist is left out, and the row shows "Excl." followed by that unit.',
            'The Sub-Prep itself has no row in the report. Only its raw materials do.',
            'A raw material whose only movement in the period is a wasted Sub-Prep is now listed.',
            'The BOM is read as it is on the day the report is opened, the same way sales are.',
            'The Qty Variance / Cost Variance Report and the Current SOH of the month end count template use the same figures, so they include it too.',
        ],
        affects: 'Finance and inventory analysts, and stores that review their month end variance.',
    },
    {
        date: '2026-10-05',
        module: 'Wastage Report',
        type: 'improved',
        title: 'The Wastage Report lists a wasted Sub-Prep by its POS Code, name and UOM',
        summary:
            'A Sub-Prep line on a wastage record is shown in the Wastage Report like any other line, with the POS Code, the name and the UOM of the Sub-Prep in place of an item of the SAP Masterlist.',
        rules: [
            'The search and the item filter also find a Sub-Prep by its POS Code or its name.',
            'In the top waste items of each month, a Sub-Prep is ranked as one item of its own, at its recorded cost. Its raw materials are not ranked for it.',
            'The Excel exports of the Wastage Report and of Wastage Record show the same code, name and UOM.',
        ],
        affects: 'Users who review the Wastage Report.',
    },
    {
        date: '2026-10-05',
        module: 'POS Masterlist',
        type: 'new',
        title: 'POS Masterlist items now have a UOM that can be typed on Create POS Item and Edit BOM Details',
        summary:
            'A POS item had no place to record its unit. A UOM field is now on Create POS Item and on Edit BOM Details, and the unit is shown wherever the item is listed.',
        steps: [
            'Open POS Masterlist and click "Create New Item", or click the edit button of an item.',
            'Type the unit in UOM, such as Gm, Cup or Pc.',
            'Click "Create", or "Update FG Details" when editing.',
        ],
        rules: [
            'UOM is optional and can be left blank.',
            'UOM is typed freely, up to 50 characters. It is not checked against the units in the SAP Masterlist.',
            'UOM is shown as a column in POS Masterlist, on the details page of the item and in the Excel export.',
            'The file format of "Update List" has a UOM column. A file that has no UOM column leaves the UOM of every item as it is. A blank cell under a UOM column clears the UOM of that item.',
            'UOM is for reference only. It does not change the BOM, the stock deducted for a sale or any report.',
        ],
        affects: 'Users who maintain the POS Masterlist.',
    },
    {
        date: '2026-10-05',
        module: 'POS Masterlist',
        type: 'improved',
        title: 'Category is now filled in on Edit BOM Details in POS Masterlist',
        summary:
            'When a POS item was opened for editing, Category showed "Select a Category" even though the item had one, because the list offered only the names in Menu Categories. The Category of the item is now shown, and the list offers the same categories as Create POS Item.',
        rules: [
            'The Category list offers every name in Menu Categories and every category already used by a POS item of the entity.',
            'A category that is not in the list can be typed.',
            'The X in the Category box clears the category of the item.',
            'Nothing was lost before: an item saved while its Category looked empty kept the category it had.',
        ],
        affects: 'Users who maintain the POS Masterlist.',
    },
    {
        date: '2026-10-05',
        module: 'Wastage Record',
        type: 'improved',
        title: 'Search Items on Create Wastage Record and Edit Wastage Record now finds a product by its POS Code or POS Description and lists its ingredients',
        summary:
            'Search Items found an item only by its Item Code or Item Description in the SAP Masterlist. Typing the POS Code or the name of a product, such as SP-0001 or Chocolate Mix, found nothing, so the store had to know every ingredient of the product first. Search Items now also looks in the BOM List and shows the ingredients of the product, so they can be added to the wastage record.',
        steps: [
            'Open Wastage Record and click "Create Wastage Record", or edit a pending record.',
            'Choose the Store Branch.',
            'In Search Items, type at least 3 characters of the POS Code or the POS Description of the product that was wasted.',
            'The list shows the heading "Ingredients of" with the POS Code and the name of the product. Under it are the ingredients of its recipe, each with its Item Code, Item Description, UOM, the quantity the recipe uses and the stock of the store.',
            'Click an ingredient, then click "Add Items" on Create Wastage Record or "Add Item" on Edit Wastage Record.',
            'Enter the quantity that was wasted.',
        ],
        rules: [
            'The product itself is not added to a wastage record, unless it is a Sub-Prep. Only its ingredients can be chosen, because the stock of a store is kept per ingredient.',
            'A product is found by its POS Code or its POS Description in the BOM List. An item is still found by its Item Code or Item Description in the SAP Masterlist.',
            'When the text typed matches both items and products, the items are listed first under "Items" and the products follow. The link beside "Items" jumps to the products.',
            'Each ingredient is listed once for a product, in the BOM UOM of the recipe. "Recipe uses 100 Gm" is the BOM Qty of that ingredient for one product. When the recipe has the same ingredient on more than one line, the quantities are added together.',
            'When the BOM UOM is not a unit of the item in the SAP Masterlist, the ingredient is listed in the unit its stock is kept in.',
            'An ingredient that is inactive or is not in the SAP Masterlist is not listed.',
            'An ingredient with no stock in the Store Branch is listed but cannot be added. It is greyed out and marked "Out of stock" and "Cannot be added".',
            'The quantity of a new line still starts at 1. The quantity the recipe uses is shown under the item in the cart as a guide, and the store enters the quantity that was actually wasted.',
            'One search lists up to 10 products. When more products match, the list says so. Type more of the name or code to narrow it down.',
            'When nothing matches, the list says "No items or products found matching" followed by the text typed.',
            'Only the products in the BOM List of the entity you are logged in to are searched.',
        ],
        affects: 'Store users who record wastage.',
    },
    {
        date: '2026-10-05',
        module: 'Wastage Record',
        type: 'new',
        title: '"Add all" in Search Items adds every ingredient of a product that has stock to the cart in one click',
        summary:
            'When a product is wasted, all of its ingredients are usually wasted with it. Each ingredient had to be searched and added one at a time. The heading of a product in Search Items now has an "Add all" button that puts every ingredient of that product that has stock in the cart at once.',
        steps: [
            'On Create Wastage Record or Edit Wastage Record, type the POS Code or the name of the product in Search Items.',
            'Click "Add all" on the heading of the product. The number on the button is how many ingredients will be added.',
            'For each line in the cart, enter the quantity that was wasted, choose the reason and attach the evidence.',
            'Click "Save Wastage Record", or "Update Wastage Record" when editing.',
        ],
        rules: [
            'The button is shown when two or more ingredients are listed for the product and at least one of them has stock.',
            'When every ingredient has stock, the button reads "Add all" with the number of ingredients, such as "Add all 2".',
            'When some ingredients have no stock, the button reads "Add 1 in stock", with the number of ingredients that have stock. Only those are added.',
            'When no ingredient has stock, the heading shows "All out of stock" and there is no button.',
            'An ingredient that is already in the cart is not added a second time. The message says how many ingredients were added, how many were already in the cart and how many were not added because they are out of stock.',
            'Each line is added with a quantity of 1 and the reason Spoilage. The quantity the recipe uses is shown under the item as a guide.',
            'Every line still needs a quantity above 0 and at least one evidence image before the record can be saved, the same as an item added one at a time.',
            'Nothing is saved until the wastage record is saved.',
        ],
        affects: 'Store users who record wastage.',
    },
    {
        date: '2026-10-05',
        module: 'Wastage Record',
        type: 'improved',
        title: 'An item that is out of stock can no longer be added in Search Items on Create Wastage Record and Edit Wastage Record',
        summary:
            'Search Items listed an item with a Stock of 0 as "Out of stock" but still let it be chosen and added to the cart. An item with no stock in the Store Branch is now shown greyed out with "Cannot be added", and it cannot be chosen.',
        rules: [
            'An item can be added only when its Stock in the Store Branch chosen on the record is above 0.',
            'An item with a Stock of 0 or below stays in the list, greyed out and marked "Out of stock" and "Cannot be added". Clicking it does nothing, and the arrow keys skip it.',
            'The Stock shown is for the UOM of that row. 2 Bag of an item with 1,000 Gm per Bag is shown as 2,000 on its Gm row.',
            'The rule is the same for an item found by its Item Code or Item Description and for an ingredient listed under a product.',
            'Lines that are already on a wastage record being edited are kept. The rule applies when an item is added.',
            'The Negative Stock on Approval setting in Wastage Settings is not changed. It still decides what happens at approval when the quantity wasted is more than the stock.',
        ],
        affects: 'Store users who record wastage.',
    },
    {
        date: '2026-10-05',
        module: 'Wastage Record and Interco Transfer',
        type: 'improved',
        title: 'Search Items now says right away when nothing is found, and marks the text you typed',
        summary:
            'When a search found nothing, the box showed no message until it was clicked again, so it looked as if the search was still running. After an item was chosen, clicking the box again could also show "No items found" for the item just chosen. The message now appears as soon as the search finishes, and the text typed is marked in every result.',
        rules: [
            'When nothing matches, the message appears as soon as the search finishes.',
            'The text typed is marked in yellow in the Item Code or Item Description of each item found.',
            'After an item is chosen, clicking the box again shows the last results and not a "No items found" message.',
            'When there is not enough room below the box, the list opens above it and stays attached to the box.',
            'A search still needs at least 3 characters.',
        ],
        affects: 'Store users who record wastage or create interco transfers.',
    },
    // ---------------------------------------------------------------- October 4, 2026
    {
        date: '2026-10-04',
        module: 'Qty Variance / Cost Variance Report',
        type: 'improved',
        title: 'Actual Inventory, Theoretical Inventory and Qty Variance now match the Inventory Movement Report',
        summary:
            'The two reports did not agree. For cups, lids and other supplies, the Qty Variance / Cost Variance Report showed a shortage that the Inventory Movement Report had already explained as Supplies Used. An item counted in two units was also added up as if both were the same unit. The report now takes its quantities from the same calculation as the Inventory Movement Report: Actual Inventory is its Actual MEC, Theoretical Inventory is its Theoretical SOH and Qty Variance is its Variance.',
        steps: [
            'Open the Qty Variance / Cost Variance Report and choose the count in "MEC Scheduled Date".',
            'Under the filters, read the line that starts with "Stock movements from". It gives the dates that the count covers.',
            'To compare, open the Inventory Movement Report for the same store and enter those same dates. The quantities are the same on both reports.',
            'Click the arrow under "Details" on a row to see what makes up its Theoretical Inventory: Beg Bal, Received, Inbound Interco, Sales, Wastage, Supplies Used and Outbound Interco.',
        ],
        rules: [
            'Theoretical Inventory = Beg Bal + Received + Inbound Interco - Sales - Wastage - Supplies Used - Outbound Interco.',
            'Qty Variance = Actual Inventory - Theoretical Inventory.',
            'The dates covered start on the 1st of the month being counted and end on the MEC Scheduled Date. Stock received, sold or wasted after that date is not included.',
            'When a count is scheduled in the following month, the dates end on the last day of the month being counted. The March count scheduled on April 5, for example, covers March 1 to March 31.',
            'Beg Bal is the count of the month before.',
            'For supplies (items with the Item Type Operating Supplies or Cleaning Supplies, or the Supplies category in Supplier Items), stock that the count does not find is treated as Supplies Used and not as a shortage. A cup with 0.6 Sleeve at the start, 1 Sleeve received and 1 Sleeve counted has 0.6 Supplies Used, a Theoretical Inventory of 1 and a Qty Variance of 0.',
            'When the count of a supplies item finds more stock than expected, the extra stays as a Qty Variance.',
            'An item counted in more than one unit is shown on one row, with every quantity converted to the UoM shown. 1 Case and 24 Can of an item with 48 Can per Case is shown as 1.5 Case.',
            'A quantity in a unit that has no conversion in the SAP Masterlist is left out, and the row shows "Excl." followed by that unit.',
            'Only counts approved at Level 2 are shown.',
        ],
        affects: 'Finance and inventory analysts who review count variances.',
    },
    {
        date: '2026-10-04',
        module: 'Qty Variance / Cost Variance Report',
        type: 'improved',
        title: 'UoM is now the base unit of the item and Cost is the cost of that unit, so Actual Cost, Theoretical Cost and Cost Variance are correct',
        summary:
            'The Cost column showed the latest supplier price of the item, whatever unit that price was for, even when the UoM column showed a different unit. An item priced at 37.50 per Can was shown as 37.50 per Case, so Actual Cost, Theoretical Cost and Cost Variance were far too low. The UoM is now the base unit of the item, the same unit the Inventory Movement Report uses, and Cost is converted to that unit.',
        rules: [
            'UoM is the base unit of the item in the SAP Masterlist. It is the unit the stock of the item is kept in.',
            'When a supplier prices the item in that unit, that price is the Cost.',
            'When the item is priced only in another unit, the price is converted with the conversion in the SAP Masterlist. 37.50 per Can with 48 Can per Case is shown as 1,800.00 per Case.',
            'An item with no active supplier price, or priced only in a unit that has no conversion to the UoM shown, has a Cost of 0.',
            'Actual Cost = Cost x Actual Inventory. Theoretical Cost = Cost x Theoretical Inventory. Cost Variance = Actual Cost - Theoretical Cost.',
            'The Excel export shows the same UoM, Cost and amounts as the page.',
        ],
        affects: 'Finance and inventory analysts who review count variances.',
    },
    {
        date: '2026-10-04',
        module: 'MEC Approval 2nd Level',
        type: 'new',
        title: '"Reject" button on MEC Approval 2nd Level: a Level 2 approver can send a count back to the store',
        summary:
            'Only the Level 1 approver could reject a month end count. Once a count reached MEC Approval 2nd Level it could only be approved, even when it was wrong. The Level 2 page now has a "Reject" button beside "Approve" that works the same way as the one on MEC Approval 1st Level: the count goes back to the store and uploading reopens for that store.',
        steps: [
            'The Level 2 approver opens the count in MEC Approval 2nd Level and clicks "Reject".',
            'In "Reject Month End Count", the approver types the Reason and sets "Allow re-upload until". The form suggests three days ahead at 11:59 PM.',
            'The approver clicks "Reject and reopen upload". The count leaves the Level 2 list and is returned to the store.',
            'On the Month End Count page the store sees that its count was rejected at Level 2, by whom, when and why, and the upload form is open again.',
            'The store corrects the count and uploads again. The new upload fully replaces the rejected one.',
            'The new count is approved again at Level 1 first, and then at Level 2.',
        ],
        rules: [
            'A reason is required, and the re-upload deadline must be in the future.',
            'Rejecting at Level 2 needs the "approve month end count level 2" permission, the same one used to approve.',
            'Only a count that is waiting for Level 2 approval can be rejected here. A count already approved at Level 2 cannot be rejected, because its stock has been updated.',
            'Rejecting does not change any stock. Stock is updated only when a count is approved at Level 2.',
            'Uploading reopens for that store until the deadline, even if the regular upload window has already closed.',
            'If the store was already given a later reopen date, the later date is kept. A rejection never shortens it.',
            'The store and the approvers are shown which level rejected the count, for example "Rejected at Level 2".',
            'A record of each rejection (who, at which level, why and how many items) is kept even after the store uploads the replacement.',
        ],
        affects: 'Level 2 approvers, Level 1 approvers and store users.',
    },
    {
        date: '2026-10-04',
        module: 'MEC Approval 2nd Level',
        type: 'improved',
        title: 'MEC Schedule Date on MEC Approval 2nd Level now shows the correct day',
        summary:
            'When a count was opened in MEC Approval 2nd Level, the MEC Schedule Date in Schedule Details was shown one day early. A count scheduled for September 30 was shown as 09/29. It now shows the same date as MEC Approval 1st Level and the schedule itself.',
        rules: [
            'Only the date shown on the page was wrong. The count, its approval and the stock update always used the correct schedule.',
        ],
        affects: 'Level 2 approvers.',
    },
    // ---------------------------------------------------------------- October 3, 2026
    {
        date: '2026-10-03',
        module: 'Wastage Settings',
        type: 'new',
        title: '"Negative Stock on Approval" setting: allow or block approving wastage when stock on hand is not enough',
        summary:
            'A wastage could not be approved while any of its items had less stock on hand (SOH) than the quantity wasted. Wastage Settings now has a "Negative Stock on Approval" setting that decides this. It is turned on: wastage can be approved even when the stock on hand is not enough, and that stock on hand goes below zero.',
        steps: [
            'Open Wastage Settings.',
            'Under "Negative Stock on Approval", choose "Allow negative stock" or "Block approval". The badge beside the title shows whether it is On or Off, and a red warning explains what "Allow negative stock" does.',
            'Click "Save Changes".',
            'Read the "Save Wastage Settings?" message. It says in capitals whether negative stock will be allowed or blocked. Click "Yes, save settings" to save, or "Cancel" to go back without saving.',
        ],
        rules: [
            'The setting is on, so negative stock on hand is allowed until someone changes it.',
            'The setting applies to every store.',
            'With "Block approval", a wastage cannot be approved while any item does not have enough stock on hand, as before.',
            'Only users with the "manage wastage settings" permission can open Wastage Settings and change it.',
        ],
        affects: 'Administrators who manage Wastage Settings, and everyone who approves wastage.',
    },
    {
        date: '2026-10-03',
        module: 'Wastage Approval 1st Level and 2nd Level',
        type: 'improved',
        title: 'Approve Wastage with negative stock on hand after confirming the "Approve with Negative Stock?" message',
        summary:
            'On Wastage Approval 1st Level and Wastage Approval 2nd Level, a wastage with an item that had too little stock on hand was refused with "Cannot approve wastage due to insufficient stock for some items." While "Negative Stock on Approval" is turned on in Wastage Settings, it can now be approved, after the approver confirms which items will go to negative stock on hand.',
        steps: [
            'Open the wastage from Wastage Approval 1st Level or Wastage Approval 2nd Level.',
            'A red box at the top says "Not enough stock on hand" and names the items that will go negative.',
            'Click "Approve Wastage". The "Approve with Negative Stock?" message lists each item with its Current SOH, the Wastage quantity and the SOH After approval.',
            'Click "Yes, approve with negative stock" to approve, or "Cancel" to go back and correct the quantity first.',
        ],
        rules: [
            'Example: Chocolate Chip Walnut Cookies (pack of 8) with 0 on hand and 0.75 Pack wasted are approved and the stock on hand becomes -0.75 Pack.',
            'A store that never had the item starts from 0, so its stock on hand becomes the negative of the quantity wasted.',
            'When wastage needs two approval levels, stock is taken off only at Level 2. The 1st Level message then warns that the stock on hand will go negative when Level 2 approves it.',
            'If the stock on hand changed after the page was opened and an item would now go negative, the approval stops with "Some items will go to negative stock. Review them and approve again to confirm."',
            'An item whose unit cannot be converted to its stock unit still cannot be approved. The message is "Cannot approve wastage: some items have no stock unit to deduct from."',
            'When "Negative Stock on Approval" is turned off in Wastage Settings, approval is refused for any item without enough stock on hand, as before.',
        ],
        affects: 'Users who approve wastage at Level 1 or Level 2.',
    },
    // ---------------------------------------------------------------- October 2, 2026
    {
        date: '2026-10-02',
        module: 'Inbound Orders (Receiving)',
        type: 'new',
        title: '"Final Receive All" button: receive everything and lock the delivery',
        summary:
            '"Confirm Receive All" posts what was received to stock but leaves the delivery open, so it was never clear when receiving was finished. Receiving History now has a "Final Receive All" button beside "Confirm Receive All". It is the last step for a delivery: it receives every remaining item and then locks the item list so nothing on it can be changed again.',
        steps: [
            'Open the order from Inbound Orders and attach the delivery receipt and an image.',
            'Record the received quantities, add any unlisted items, and use "Confirm Receive All" as often as needed. The list stays open after it.',
            'When the delivery is complete, click "Final Receive All".',
            'Read the "Final Receive All?" message. It says how many items not yet confirmed will be received now. Click "Final Receive All" to finish, or "Cancel" to go back.',
            'The page then shows "Finalized with Final Receive All" with the date and the name of the user who did it.',
        ],
        rules: [
            '"Final Receive All" receives every item not yet confirmed exactly as "Confirm Receive All" does, at the quantity recorded on its line, and posts it to stock.',
            'After "Final Receive All", no item can be added, edited or received on that delivery. "Add Unlisted Item", "Confirm Receive All", "Final Receive All" and the edit buttons are removed from the page, and the system refuses any change to the items.',
            'It cannot be undone.',
            'The button stays locked until the order has a delivery receipt and an image attached.',
            'Delivery receipts and images can still be added after the delivery is finalized. Only the item list is locked.',
            'Users with the "receive orders" permission can use it, the same as "Confirm Receive All".',
        ],
        affects: 'Store users who receive deliveries.',
    },
    {
        date: '2026-10-02',
        module: 'Inbound Orders (Receiving)',
        type: 'improved',
        title: 'No more 3-day limit for correcting a delivery: it stays open until "Final Receive All"',
        summary:
            'Received quantities could only be corrected, and unlisted items added, until the end of the third day after the delivery date. That limit is removed. A delivery now stays open for corrections until someone clicks "Final Receive All".',
        rules: [
            'Received quantities can be edited and "Add Unlisted Item" can be used on any delivery that has not been finalized, however old it is.',
            'Deliveries whose 3-day window had already closed are open again until they are finalized.',
            'A delivery receipt and an image must still be attached before any quantity is recorded.',
        ],
        affects: 'Store users who receive deliveries.',
    },
    {
        date: '2026-10-02',
        module: 'Inbound Orders (Receiving)',
        type: 'removed',
        title: '"SAP Masterlist" tab removed from "Add Unlisted Item"',
        summary:
            'The "Add Unlisted Item" dialog had two tabs, "Supplier Items" and "SAP Masterlist". The "SAP Masterlist" tab has been removed for now. Unlisted items are picked from the order\'s supplier item list only, as before.',
        rules: [
            'The dialog lists the active items of the order\'s supplier that are not yet on the order, once for each unit the supplier lists.',
            'An unlisted item is received at that supplier\'s cost. The cost box and the "Receive at zero cost?" question are gone.',
            'An item that is not in the order\'s supplier item list cannot be added. When every item of the supplier is already on the order, the dialog says "All items are already on this order".',
            'Lines already added from the SAP Masterlist stay on their orders as they are.',
        ],
        affects: 'Store users who receive deliveries.',
    },
    {
        date: '2026-10-02',
        module: 'Dashboard',
        type: 'improved',
        title: 'Success Rate now counts every ticket type from Helpdesk, not only MEC',
        summary:
            'On the Success Rate tab, Incoming and Closed come from Helpdesk, but only MEC tickets were being counted. Order, Commit, Receiving, Wastage, Sales Upload and Admin / Technical Concerns tickets showed 0 even after they were tagged in Helpdesk. All seven ticket types are now counted, including in past weeks.',
        rules: [
            'A ticket counts under the DAVID ticket type set on its Helpdesk item. Renaming the item in Helpdesk no longer stops its tickets from being counted.',
            'A new Helpdesk item counts only after its "DAVID Success Rate" type is picked on the item in Helpdesk. Items left as "Not counted", such as Account or the Wastages Concern items, are not counted.',
            'Incoming is the tickets opened in that week, Monday to Sunday. A ticket opened on a Sunday belongs to the week that ends that day.',
            'Closed is those same tickets that are now closed. Resolved and waiting tickets are not closed yet.',
            'For Nono\'s, every DAVID ticket counts, whichever company or mailbox it came through (head office TGI tickets and Coffee Bean tickets included), until Coffee Bean starts using the system.',
            'A partner escalation copy of a ticket is not counted a second time.',
            'Helpdesk counts are kept for up to 5 minutes. "Refresh from Helpdesk" fetches them at once.',
        ],
        affects: 'Management and anyone reading the Success Rate tab, and Helpdesk admins who manage the DAVID items.',
    },
    {
        date: '2026-10-02',
        module: 'BOM List',
        type: 'new',
        title: '"Create New Item" button to add one BOM line without uploading a file',
        summary:
            'A BOM line could only be added by importing an Excel file. The BOM List now has a "Create New Item" button, like the SAP Masterlist, that opens a form for a single line and applies the same checks as the import.',
        steps: [
            'Open BOM List and click "Create New Item".',
            'Type the POS Code. Its description from the POS Masterlist appears under the box, or a note that the code is not found.',
            'Type the Item Code of the ingredient. Its description from the SAP Masterlist appears, and the BOM UOM list fills with the units SAP has for that item.',
            'Pick the BOM UOM and enter the BOM Qty, which is how much is deducted from stock for each sale.',
            'Fill in Assembly, Rec Percent, Recipe Quantity, Recipe UOM, Unit Cost and Total Cost if they apply.',
            'Click Create. The new line appears in the BOM List.',
        ],
        rules: [
            'The POS Code must already be in the POS Masterlist, and the Item Code must already be in the SAP Masterlist. Add them there first.',
            'The BOM UOM must be one of the units SAP has for the item. It is picked from a list, not typed.',
            'The BOM Qty is required and must be more than zero.',
            'A line is the POS Code, Item Code, BOM UOM and Assembly together. The same line with the same BOM Qty is refused. Edit the existing line instead.',
            'The same line with a different BOM Qty is allowed only after you confirm "Add a repeated BOM line?". Every line is deducted separately on each sale, so add it only if the recipe really uses the item more than once.',
            'A different BOM UOM or a different Assembly makes it a different line, which needs no confirmation.',
            'The POS description and the item description are taken from the masterlists. They are not typed.',
            'The button shows only for users with the "create POSMasterfile BOM" permission, the same permission as the import.',
        ],
        affects: 'Users who maintain POS recipes (BOM).',
    },
    {
        date: '2026-10-02',
        module: 'Inbound Orders (Receiving)',
        type: 'improved',
        title: '"Add Unlisted Item" can now pick any active item from the SAP Masterlist',
        summary:
            'An unlisted item could only be picked from the item list of the order\'s supplier. If the delivered item was not in that list, or every item in it was already on the order, there was nothing to pick. The "Add Unlisted Item" dialog now has two tabs, "Supplier Items" and "SAP Masterlist", so any active SAP item can be recorded.',
        steps: [
            'Open the order from Inbound Orders and click "Add Unlisted Item".',
            'The dialog opens on the "Supplier Items" tab, which lists the items of the order\'s supplier that are not on the order. If all of them are already on the order, the dialog opens on the "SAP Masterlist" tab instead.',
            'Click "SAP Masterlist" to look in the whole masterlist. Type an item code or a name in the search box. The list shows the first 50 matching items, so type more to narrow it down.',
            'Each item is listed once for every unit it has, for example Kg and Gm. Pick the row with the unit the item was delivered in.',
            'If the item is not in the supplier\'s item list, a cost box appears with a warning that the item will be received at ZERO cost. Type the cost per unit from the delivery receipt or invoice.',
            'Enter the Quantity Received, the Expiry Date if there is one, and the Reason, then click "Add Item".',
            'If the cost is still zero, the system asks "Receive at zero cost?". Choose "Go back and enter a cost" or "Receive at zero cost".',
            'Click "Confirm Receive All" to post it to stock.',
        ],
        rules: [
            'The "Supplier Items" tab shows the active items of the order\'s supplier that are not yet on the order.',
            'The "SAP Masterlist" tab shows every active item of the SAP Masterlist that is not yet on the order. Inactive SAP items are not offered and are refused.',
            'An item that is already on the order cannot be added from either tab. Record the delivered quantity on its existing line instead.',
            'When every item of a tab is already on the order, the tab says "All items are already on this order".',
            'The unit is part of the choice. The quantity is converted from the unit picked into the item\'s stock unit when it is posted, for example 500 Gm becomes 0.5 Kg.',
            'A unit that cannot be converted into the item\'s stock unit is not offered.',
            'Cost of an item in the supplier\'s item list: it is received at that supplier\'s cost. No cost is asked for.',
            'Cost of any other SAP Masterlist item: the system has no price for it, so the receiver types the cost per unit. The cost starts at zero.',
            'A zero cost is allowed, but never by accident. The dialog shows "This item will be received at ZERO cost" as soon as the item is picked, and the system asks for confirmation before saving it at zero.',
            'An item received at zero cost adds stock with no value.',
            'The other rules are unchanged: a delivery receipt and an image must be attached first, the quantity must be more than zero, a reason is required, and items can be added until the end of the third day after the delivery date.',
        ],
        affects: 'Store users who receive deliveries, and finance staff who review receiving costs.',
    },
    {
        date: '2026-10-02',
        module: 'Inbound Orders (Receiving)',
        type: 'improved',
        title: '"Add Unlisted Item" is always shown until the 3-day window closes',
        summary:
            'The "Add Unlisted Item" button under Receiving History disappeared whenever every item of the order\'s supplier was already on the order, which made it look like the feature was missing. The button now stays on the page for as long as the delivery can still be corrected.',
        rules: [
            '"Add Unlisted Item" is shown on every order from the time it is ready to receive until the end of the third day after its delivery date. This includes the days after "Confirm Receive All" was done.',
            'The three days are counted from the order\'s delivery date, not from the day "Confirm Receive All" was clicked.',
            'After the 3-day window closes the button is removed, and the page shows the date the window closed.',
            'The button is locked, not hidden, while the order has no delivery receipt or no image attached. Hovering over it shows what is missing.',
            'If the supplier has no item left that is not already on the order, the button still opens the dialog, and the dialog says "All items are already on this order".',
        ],
        affects: 'Store users who receive deliveries.',
    },
    {
        date: '2026-10-02',
        module: 'Inbound Orders (Receiving)',
        type: 'improved',
        title: '"Confirm Receive" button renamed to "Confirm Receive All"',
        summary:
            'The button under Receiving History on an order\'s receiving page was called "Confirm Receive", which did not say that it confirms every pending line in one go. It is now called "Confirm Receive All". Only the name changed. What the button does is the same as before.',
        rules: [
            '"Confirm Receive All" posts all received quantities that are still pending to stock at once. It does not confirm one line at a time.',
            'The button shows only while the order has received quantities that are not yet confirmed.',
            'The button stays locked until the order has a delivery receipt and an image attached.',
            'The system asks you to confirm first, because the action cannot be undone.',
            'The Confirm Receive button on Interco Receiving keeps its name.',
        ],
        affects: 'Store users who receive deliveries.',
    },

    // ---------------------------------------------------------------- October 1, 2026
    {
        date: '2026-10-01',
        module: 'Users',
        type: 'new',
        title: 'Tick every live store at once when editing a user',
        summary:
            'The store list on the Edit User page has a new "Check All Live Stores" switch, so an administrator no longer has to look for and tick each live store one by one.',
        steps: [
            'Open Users and edit the user.',
            'In the store list, every store that is already live carries a green "Live" tag.',
            'Turn on "Check All Live Stores" to tick all of them in one go. The green counter beside the switch shows how many stores are live.',
            'The "Check All Branches" switch now also shows how many stores are ticked out of the total, for example "12 of 40 checked".',
            'Save the user.',
        ],
        rules: [
            'A store is live once it has placed its first order in Mass Orders. This is the same definition the Go-Live Stores tab on the Dashboard uses.',
            'Turning the switch on adds the live stores to whatever is already ticked. Nothing gets unticked.',
            'Turning the switch off unticks the live stores only. Stores that are not live stay exactly as they were.',
            'The switch cannot be used while no store is live yet.',
        ],
        affects: 'Administrators who create and maintain user accounts.',
    },
    {
        date: '2026-10-01',
        module: 'Inbound Orders (Receiving)',
        type: 'improved',
        title: 'Receiving History now says what each line is waiting for',
        summary:
            'Every line that was not yet received used to show "Pending", which did not tell the store whether the delivery could be received or was still waiting on the commissary. Each line now shows its real stage.',
        rules: [
            'Received (green): the delivered quantity has been recorded for the line.',
            'To Receive (purple): the line is committed and is waiting for the store to receive it. A line also counts as committed when the whole order is already Committed, Received or Incomplete.',
            'To Commit (blue): the line has not been committed yet.',
            'The colours match the Receiving History shown on the Mass Orders page.',
        ],
        affects: 'Store users who receive deliveries, and anyone who reviews an order\'s receiving history.',
    },
    {
        date: '2026-10-01',
        module: 'Inventory Movement Report',
        type: 'new',
        title: 'Variance column added beside Actual MEC',
        summary:
            'Under Final Balance the report now shows the difference between what the store counted and what the system expected, so you no longer have to subtract the two columns yourself.',
        rules: [
            'Variance = Actual MEC minus Theoretical SOH.',
            'A positive variance means the count found more stock than the books. A negative variance means the count found less.',
            'The column sits to the right of Actual MEC on the screen, in the PDF and in the Excel export.',
        ],
        affects: 'Finance, inventory analysts and area managers who read the report.',
    },
    {
        date: '2026-10-01',
        module: 'Month End Count',
        type: 'improved',
        title: 'A store cannot upload its count while it still has unfinished transactions',
        summary:
            'Previously only the template download was held back. A store with pending deliveries or wastage could still upload a count, even though its stock figures were not final. The upload now follows the same checks as the download.',
        steps: [
            'The store opens Month End Count.',
            'The system reviews the store\'s transactions from the 1st of the month being counted up to today.',
            'If anything is unfinished, the store is taken out of the upload form and a notice lists exactly what it has to finish, with links to each item.',
            'Once everything is finished, the store appears in the upload form again and can upload its count, as long as the upload window is still open.',
        ],
        rules: [
            'These hold back both the template and the upload: an order that is not yet received (still for approval, or still to be received); a received order with received quantities not yet approved; an interco transfer coming into the store that has not been received; a wastage record not yet approved at Level 2; and the previous month\'s count not yet approved at Level 2.',
            'An approved order that has not been committed is simply treated as not yet received. There is no separate "waiting for commit" condition.',
            'These do NOT hold a store back: an interco transfer the store is sending out but has not committed, and stock (SOH) adjustments still waiting for approval.',
            'The check runs up to today, so a new delivery left unreceived during the upload window can hold the store again.',
            'The upload window still applies first. A store that clears its pending work after the deadline needs its upload reopened, like any other late store.',
            'For a user who handles several stores, the upload form shows only for the stores that are allowed to upload.',
        ],
        affects: 'Store users who take the count, and the approvers who follow up late stores.',
    },
    {
        date: '2026-10-01',
        module: 'Month End Count',
        type: 'improved',
        title: 'Template "Current SOH" now covers the month being counted',
        summary:
            'A count is taken after its month ends: the September count is taken on October 1. The template was reading stock from the 1st of the calendar month, so on October 1 it looked at an empty October and every Current SOH came out as zero. Zeros were also printed as blank cells, which looked like a missing column.',
        rules: [
            'The period starts on the 1st of the month of the count the store takes next, and runs up to today.',
            'The "next count" is the latest scheduled count the store has not submitted yet. A rejected count is treated as not submitted. If the store is up to date, it is the next count on the schedule.',
            'A zero stock balance is now printed as 0. The cells the store fills in stay blank.',
        ],
        affects: 'Store users who download the count template.',
    },
    {
        date: '2026-10-01',
        module: 'Qty Variance / Cost Variance Report',
        type: 'improved',
        title: 'Pick the count from a list of MEC Scheduled Dates',
        summary:
            'The report used to ask for a free From and To date, which often matched no count or the wrong one. You now choose the count itself from a dropdown.',
        rules: [
            'A month end count is identified by its MEC Scheduled Date, not by a calendar month. The March 2026 count, for example, is dated April 5.',
            'The dropdown lists the scheduled dates. A date with no approved count is shown but cannot be selected.',
            'The report shows one count at a time.',
        ],
        affects: 'Finance and inventory analysts who review count variances.',
    },
    {
        date: '2026-10-01',
        module: 'Adoption Rate Tracking',
        type: 'improved',
        title: 'Only go-live stores are measured, and Commit and Sales Upload are always scored on time',
        summary:
            'Stores that have not started using the system were pulling the adoption figures down, and two indicators were measuring steps that are no longer part of the process. The report now measures only live stores and scores those two indicators at 100%.',
        rules: [
            'A store is measured starting from the Monday of the week it went live. Going live means placing its first order in Mass Orders, the same definition as the Go-Live Stores tab.',
            'Days before a store\'s go-live week, and stores that are not live at all, are left out of every indicator, the Overall tab, the Dashboard chart and the Success Rate transaction counts.',
            'Commit indicator: committing is no longer required before receiving, so every order that needs a commit is scored "Yes". DROPS, CPO and PUL-O finished goods stay "N/A". Commit dates are still shown for reference.',
            'Sales Upload indicator: sales now post automatically from the POS, so each day of a live store is scored "Yes" whether or not a file was uploaded. The "Uploaded?" column, upload date and working days still show what actually happened.',
            'My Actions still reminds stores that are not live yet about their orders and sales uploads.',
            'An excuse can only be requested for a row that is in the report, so it cannot be requested for a store that is not live.',
        ],
        affects: 'Management and operations teams who track adoption and success rates.',
    },
    {
        date: '2026-10-01',
        module: 'Adoption Rate Tracking',
        type: 'removed',
        title: '"Request excuse" link removed from Delivery Logging Timeliness',
        summary:
            'Stores can no longer file an excuse for a late delivery log from this tab.',
        rules: [
            'Excuses that were approved before the link was removed still show as "Excused" on the report.',
        ],
        affects: 'Store users and the approvers of business rule exceptions.',
    },

    // ---------------------------------------------------------------- September 30, 2026
    {
        date: '2026-09-30',
        module: 'Masterfile',
        type: 'new',
        title: 'Add a single SAP item, supplier item or POS item without uploading a file',
        summary:
            'Adding one item used to mean preparing and importing an Excel file. Each masterfile now has a Create form that applies the same checks as the import.',
        steps: [
            'Open SAP Masterlist, Supplier Items or POS Masterlist and click Create.',
            'Fill in the form and save.',
            'If a check fails, the form says which field is wrong and why, and nothing is saved.',
        ],
        rules: [
            'SAP item: Item Code, Description, Alt Qty, Alt UOM, Base Qty and Base UOM are required, and both quantities must be more than zero.',
            'SAP item: a row with the same Item Code, Alt UOM and Base UOM as an existing one is refused. Edit the existing row instead.',
            'SAP item: an item keeps one base unit. A different base unit is refused, unless it restates a pack already on file (Case = 48 Can, then Case = 18,720 Gm).',
            'SAP item: Item Type is optional, and only active types can be picked.',
            'Supplier item: you can only add items for suppliers assigned to you.',
            'Supplier item: the Item Code must already be in the SAP Masterfile, and the unit must be one of that item\'s SAP units. If not, the form lists the units you can use.',
            'Supplier item: the same item and unit already in that supplier\'s list is refused. Cost is required. A blank item name takes the SAP description.',
            'POS item: POS Code, Description and SRP are required, and the POS Code must not already exist in the entity. A category can be picked from the list or typed in.',
        ],
        affects: 'Masterfile maintainers.',
    },
    {
        date: '2026-09-30',
        module: 'CS Mass Commits',
        type: 'new',
        title: 'New permission for committing CONTROL items',
        summary:
            'Access to edit commits was decided only by the item\'s category. A separate "edit control commits" permission now lets a role handle CONTROL items without opening everything else.',
        rules: [
            'An item classified as CONTROL can be edited by a user with "edit control commits", whatever its category.',
            'For all other items the category decides: Finished Goods need "edit finished good commits", every other category needs "edit other commits".',
            'The control permission does not open items that are not classified as CONTROL.',
            'The same rule covers quantity edits, unit changes and Confirm All. Confirm All commits only the lines the user is allowed to edit and skips the rest.',
            'The permission is granted per role on the Roles page.',
        ],
        affects: 'Commissary staff who commit orders, and administrators who set up roles.',
    },
    {
        date: '2026-09-30',
        module: 'General',
        type: 'improved',
        title: 'Success messages appear once instead of twice',
        summary:
            'After saving or importing, the green confirmation message popped up twice on several pages (SAP Masterlist, POS Masterlist, Supplier Items, Month End Count Templates, Ordering Cut off, Suppliers and Sales/Budget Uploader). Each action now shows a single message.',
        affects: 'Everyone.',
    },

    // ---------------------------------------------------------------- September 29, 2026
    {
        date: '2026-09-29',
        module: 'Dashboard',
        type: 'improved',
        title: 'Small drops in Success Rate are now visible on the chart',
        summary:
            'Success Rate usually sits just under 100%, so on a 0 to 100 scale a drop to 99.87% looked like a flat line at 100%. The rate is now drawn in its own zoomed section of the chart and labelled to two decimal places.',
        affects: 'Management and anyone reading the Success Rate tab.',
    },

    // ---------------------------------------------------------------- September 28, 2026
    {
        date: '2026-09-28',
        module: 'Month End Count',
        type: 'new',
        title: 'A Level 1 approver can reject a count and send it back to the store',
        summary:
            'A count uploaded with mistakes could not be corrected: the approver could only approve it. The Level 1 approver can now reject it, which returns it to the store and reopens the upload.',
        steps: [
            'The Level 1 approver opens the count in MEC Approval 1st Level and chooses Reject.',
            'The approver types the reason and sets a re-upload deadline. The form suggests three days ahead at 11:59 PM.',
            'The count is returned to the store, and uploading is reopened for that store until the deadline, even if the regular upload window has already closed.',
            'On the Month End Count page the store sees that its count was rejected, by whom, when and why.',
            'The store corrects the count and uploads again. The new upload fully replaces the rejected one.',
            'The new count goes through Level 1 and Level 2 approval as usual.',
        ],
        rules: [
            'A reason is required, and the re-upload deadline must be in the future.',
            'Rejecting needs the same permission as Level 1 approval.',
            'If the store was already given a later reopen date, the later date is kept. A rejection never shortens it.',
            'A rejected count is treated as not submitted, so the store shows as outstanding again in Store Progress.',
            'A record of each rejection (who, why and how many items) is kept even after the store uploads the replacement.',
            'Only Level 1 can reject. Level 2 has no reject.',
        ],
        affects: 'Level 1 approvers and store users.',
    },
    {
        date: '2026-09-28',
        module: 'Month End Count',
        type: 'new',
        title: 'Template "Current SOH" now matches the Inventory Movement Report',
        summary:
            'The Current SOH printed on the count template now uses the same calculation as the Theoretical SOH on the Inventory Movement Report, so the two always agree. Because that figure is only right when the store\'s transactions are complete, the template is held back until they are.',
        rules: [
            'Current SOH = previous month\'s count + approved receipts + interco received − sales − wastage approved at Level 2 − interco sent out.',
            'The figure is shown in each template line\'s Bulk UOM. A line with no SAP item, or with no unit conversion, shows 0.',
            'The download is held back while the store has unfinished transactions in the period. The page lists them per store with links. See the October 1 entry for the full list of conditions.',
        ],
        affects: 'Store users who take the count.',
    },
    {
        date: '2026-09-28',
        module: 'Month End Count Schedules',
        type: 'improved',
        title: 'Store Progress can be opened for any month',
        summary:
            'Store Progress only opened when at least one store had submitted. For a past month where nobody uploaded, it could not be opened at all, which was exactly when a store\'s upload needed to be reopened.',
        steps: [
            'Open Month End Count Schedules and click the progress bar of the month.',
            'Tick the stores that still have to upload.',
            'Pick the date and time the upload should stay open until, then click Reopen.',
        ],
        rules: [
            'Store Progress opens for every month that has active stores: past, current or future, with or without submissions.',
            'Reopening needs the "reopen month end count" permission.',
            'A store that has already submitted its count cannot be reopened from here.',
        ],
        affects: 'Administrators and support staff who manage count schedules.',
    },

    // ---------------------------------------------------------------- September 25, 2026
    {
        date: '2026-09-25',
        module: 'Inventory Movement Report',
        type: 'new',
        title: '"Supplies Used" column for operating and cleaning supplies',
        summary:
            'Supplies such as gloves, cleaners and tissue are used up without anyone recording a transaction, so their usage never appeared on the report. It is now taken from the month end count.',
        rules: [
            'An item is treated as supplies when its SAP Item Type is OPERATING SUPPLIES or CLEANING SUPPLIES, or when its Supplier Items category is "Supplies".',
            'Supplies Used is the part of the book balance that the month end count did not find.',
            'It is never negative. A count higher than the books is a gain and stays in the variance.',
            'Items used through a recipe, such as cups and lids, are already counted under Sales and are not counted again here.',
            'The column appears on the screen, in the PDF and in the Excel export.',
        ],
        affects: 'Finance and inventory analysts.',
    },
    {
        date: '2026-09-25',
        module: 'BOM List',
        type: 'improved',
        title: 'A repeated BOM line with a different quantity is held for review',
        summary:
            'When an uploaded BOM file repeated a line with a different quantity, the second line silently replaced the first, so the recipe deducted the wrong amount. Such lines are now set aside for a person to decide.',
        steps: [
            'Upload the BOM file on the BOM List page.',
            'A line that matches an existing one and has the same BOM Qty simply updates that line.',
            'A line that matches an existing one but has a different BOM Qty is not imported. It appears in an amber "Needs review" box at the top of the page.',
            'Tick the rows and choose "Allow selected" or "Dismiss selected".',
        ],
        rules: [
            'Two lines are the same line when POS Code, Item Code, BOM UOM and Assembly all match.',
            'Allow: the line is added next to the existing one. Every allowed line is deducted separately on each sale, so allow it only if the recipe really uses the item more than once.',
            'Dismiss: the line is dropped from the review list without being saved.',
        ],
        affects: 'Users who maintain POS recipes (BOM).',
    },
    {
        date: '2026-09-25',
        module: 'Wastage, Interco Transfer and Stock Management',
        type: 'improved',
        title: 'Every unit of an item is offered once, with its own cost and stock',
        summary:
            'Item pickers showed only some of an item\'s units, and costs were taken from the first supplier row found for the item, so a Case could be priced as a Can. Each unit is now listed once with the right cost and stock.',
        rules: [
            'Every unit an item has in SAP (for example Case, Can, Gm) is listed, each only once.',
            'The cost is the supplier cost of the unit picked: a Case at ₱1,800, not the Can price of ₱37.50.',
            'Stock on hand is shown converted into the unit picked.',
            'In the wastage cart, the item added last is shown at the top.',
        ],
        affects: 'Store users who record wastage, interco transfers and stock adjustments.',
    },

    // ---------------------------------------------------------------- September 24, 2026
    {
        date: '2026-09-24',
        module: 'Stock Management',
        type: 'improved',
        title: 'One stock balance per item across its linked units',
        summary:
            'An item ordered by the Case and sold by the Can could end up with two separate stock balances, so receiving raised one while sales lowered the other. Linked units now share a single balance.',
        rules: [
            'Units that SAP links with a conversion (48 Can = 1 Case) share one stock balance, kept in the SAP base unit.',
            'A unit with no conversion link keeps its own balance.',
            'Quantities are converted through SAP\'s conversion chain before they are added to or taken from stock.',
            'This applies wherever stock moves: order receiving, interco sending and receiving, wastage, month end count approval and POS sales.',
            'A correction tool was added for stock history recorded under the wrong unit. It shows a preview first and changes nothing until it is confirmed.',
        ],
        affects: 'Everyone who relies on stock on hand figures.',
    },
    {
        date: '2026-09-24',
        module: 'Inventory Movement Report',
        type: 'improved',
        title: 'One row per item, in the SAP base unit, with correct totals',
        summary:
            'Items with more than one unit were counted once per unit, which doubled their totals, and ordering units were mixed with recipe units in the same row. The report now shows one row per item in a single unit.',
        rules: [
            'One row per item code.',
            'All quantities are stated in the item\'s SAP base unit. Example: 36 Gm sold of a 1,000 Gm Bag is shown as 0.036 Bag.',
            'The original ordered and received quantities are shown beside the converted figures.',
            'Orders received without a separate commit step are included in the totals.',
            'A unit that cannot be converted is listed on the row instead of being silently added in.',
        ],
        affects: 'Finance and inventory analysts.',
    },
    {
        date: '2026-09-24',
        module: 'Mass Orders',
        type: 'improved',
        title: 'Today and past delivery dates temporarily allowed for templates without a cutoff',
        summary:
            'To let stores encode orders that were already delivered, a mass order on a template with no cutoff can now be dated today or in the past. This is a temporary allowance.',
        rules: [
            'Applies only to ordering templates that have no cutoff set up.',
            'The delivery date can be today or up to 60 days back, as well as tomorrow up to 59 days ahead.',
            'Templates that do have a cutoff follow their cutoff as before.',
            'When the allowance is switched off, the earliest delivery date goes back to tomorrow.',
        ],
        affects: 'Store users who place mass orders.',
    },

    // ---------------------------------------------------------------- September 23, 2026
    {
        date: '2026-09-23',
        module: 'SAP Masterlist',
        type: 'improved',
        title: 'The same pack stated in two base units is accepted',
        summary:
            'SAP sometimes states one pack in two ways, for example Case = 48 Can and Case = 18,720 Gm. The import treated the second row as a duplicate and skipped it. Both rows now import.',
        rules: [
            'A row is identified by Item Code + Alt UOM + Base UOM.',
            'A second base unit is accepted only when the file already gave that same Alt UOM under the item\'s accepted base unit.',
            'Any other change of base unit is still refused (see the September 21 entry).',
        ],
        affects: 'Users who import the SAP masterfile.',
    },

    // ---------------------------------------------------------------- September 22, 2026
    {
        date: '2026-09-22',
        module: 'Mass Orders and DTS',
        type: 'improved',
        title: 'Templates without a cutoff are open for ordering, and the late-order request link is gone',
        summary:
            'An ordering template with no cutoff set up used to block delivery dates. It is now treated as unrestricted. The link for requesting a late order was also removed from the Mass Orders create dialog.',
        rules: [
            'A template with no cutoff accepts any delivery date from tomorrow up to 59 days ahead, for both mass orders and DTS.',
            'CPO orders remain fully unrestricted.',
            'Templates with a cutoff are enforced as before.',
            'The "late order" request link no longer appears when creating a mass order. Late-order approvals that were already granted are still honoured.',
        ],
        affects: 'Store users who place orders.',
    },
    {
        date: '2026-09-22',
        module: 'Ordering Templates',
        type: 'improved',
        title: 'Stores of every entity now appear in ordering templates',
        summary:
            'Only Nono\'s stores were showing up in ordering templates. The weekday delivery schedules (Monday to Sunday) were tied to one entity, which hid the stores of the others.',
        rules: [
            'The seven weekday delivery schedules are shared by all entities.',
            'Month end schedules that are generated now belong to the entity that generated them, so they show up for that entity.',
        ],
        affects: 'Coffee Bean & Tea Leaf and any entity other than Nono\'s.',
    },
    {
        date: '2026-09-22',
        module: 'Supplier Items',
        type: 'improved',
        title: 'Import template now comes with sample rows',
        summary:
            'The downloadable Supplier Items template now starts with three example rows that show how each column should be filled in, followed by your current items.',
        rules: [
            'The example rows are highlighted in yellow and their Item Code starts with "SAMPLE-".',
            'Example rows are ignored on upload, so sending the template back unchanged does no harm.',
        ],
        affects: 'Users who import supplier items.',
    },

    // ---------------------------------------------------------------- September 21, 2026
    {
        date: '2026-09-21',
        module: 'SAP Masterlist',
        type: 'new',
        title: 'Item Types for SAP items',
        summary:
            'SAP items can now be classified by Item Type (Food, Beverage, Operating Supplies and so on). The list of types is maintained in the system, and reports use it, for example to find supplies.',
        steps: [
            'Maintain the list of Item Types: add a type, rename it, or switch it on or off.',
            'Set an item\'s type when editing the item, or through the import file\'s "Item Type" column. The import template offers the types in a dropdown.',
            'Filter the SAP Masterlist by Item Type.',
        ],
        rules: [
            'The type belongs to the item code. All unit rows of the same item share one type.',
            'Starting list: FOOD, BEVERAGE, OPERATING SUPPLIES, RETAIL, CLEANING SUPPLIES and FOOD - OIL. Existing items were given a type based on their Month End Count template category.',
            'A type is never deleted, only deactivated. A deactivated type is no longer offered, but items that already have it keep it.',
            'A type name must be unique within the entity. Names are saved in capital letters, so "food" in a file matches FOOD.',
            'An import file that has no "Item Type" column leaves the existing types untouched.',
        ],
        affects: 'Masterfile maintainers and report users.',
    },
    {
        date: '2026-09-21',
        module: 'SAP Masterlist',
        type: 'improved',
        title: 'Rows that contradict an item\'s base unit are refused',
        summary:
            'When a file brought in an existing item under a different base unit, the import added a second set of rows. The store then counted the item twice, once per base unit, while stock moved on only one of them.',
        rules: [
            'An item has one base unit. A row that gives a different base unit is skipped.',
            'The rest of the file still imports. The skipped row appears on the skipped-items report with the reason.',
            'The base unit has to be corrected in SAP, then imported again.',
            'A file that contradicts itself is caught on its second base unit.',
            'Items that already have more than one base unit on file are left alone and remain editable.',
        ],
        affects: 'Users who import the SAP masterfile.',
    },
    {
        date: '2026-09-21',
        module: 'Qty Variance / Cost Variance Report',
        type: 'improved',
        title: 'Theoretical inventory now comes from the stock history',
        summary:
            'The report rebuilt the expected stock from orders, sales and wastage. Deliveries are recorded by the case or pack while stock is kept in base units, so pack deliveries were credited at a fraction of what arrived and the variance was wrong.',
        rules: [
            'Theoretical inventory is the system\'s stock on hand at the time of the count, the same figure Stock Management shows.',
            'Theoretical = counted quantity minus the adjustment the count made to stock at Level 2 approval.',
            'A count that needed no adjustment means the books already agreed with the count.',
            'Figures are per store and item code.',
        ],
        affects: 'Finance and inventory analysts.',
    },
    {
        date: '2026-09-21',
        module: 'Month End Count',
        type: 'removed',
        title: '"Request exception" buttons removed from the count page',
        summary:
            'A store that missed the upload window could file a one-time exception request from the Month End Count page. Those buttons were removed.',
        rules: [
            'A store that could not upload in time now contacts support, using the contact shown on the page.',
            'An authorised user reopens the upload for that store from Store Progress in Month End Count Schedules.',
        ],
        affects: 'Store users who missed the upload window.',
    },
    {
        date: '2026-09-21',
        module: 'Work Queue',
        type: 'improved',
        title: 'The automatic sync only runs when new POS data arrives',
        summary:
            'The sync was creating a Work Queue job on every check, even when nothing had changed, which filled the Work Queue with empty jobs. It now creates a job only when there is something new to post.',
        rules: [
            'The system checks for new POS data every 10 seconds. If nothing new arrived, no job is created.',
            'Receipts that were already checked and have not changed are not processed again.',
            'Older receipts that are still unresolved do not trigger new jobs on their own. They stay counted and visible in the Work Queue.',
            'Fixing a recipe (BOM) does not automatically reprocess old receipts. Support reruns them on request.',
            'When a receipt\'s header totals are zero but its lines carry amounts, the lines are used as the correct figures, and the Work Queue report notes it.',
        ],
        affects: 'Users who monitor the Work Queue.',
    },

    // ---------------------------------------------------------------- September 20, 2026
    {
        date: '2026-09-20',
        module: 'Store Transactions',
        type: 'new',
        title: 'POS sales post automatically and deduct stock',
        summary:
            'Stores used to upload a POS sales file every day. Sales now come in directly from the POS, and ingredient stock is deducted as each sale is posted.',
        steps: [
            'The store completes a sale on the POS.',
            'The sale reaches the system through the regular POS data feed.',
            'The system checks for new sales every 10 seconds.',
            'For each completed receipt it posts the sale and deducts the ingredients from stock, following the product\'s recipe (BOM).',
            'The Work Queue shows each batch under "Automated POS Sync", with a downloadable report.',
            'Stock on hand pages refresh every 10 seconds while they are open.',
        ],
        rules: [
            'Only completed receipts are posted. Voided receipts, returns and removed lines are not.',
            'Stock is deducted even when the balance is zero or not enough. The balance goes negative on purpose, to expose late receiving or missing stock.',
            'A product with no recipe is held for review and listed on the Missing BOM tab, unless it is registered as a non-inventory product.',
            'Manual upload is allowed only for a store and sales date that has no POS-posted receipt. A single POS-posted receipt protects that whole day for the store, across all terminals.',
            'In a manual file, receipts that are allowed are posted and the blocked ones are listed in the skipped report. A file containing a row with an invalid date or receipt number is rejected as a whole. Maximum file size is 20 MB.',
            'A receipt that was uploaded manually and later arrives from the POS is matched and linked. Stock is not deducted a second time.',
            'Editing a posted sale is a correction: the store, date, terminal and receipt number stay fixed, a reason is required, and the original deduction is reversed and replaced in one step.',
            'Changes to sales already posted, returns and whole-receipt cancellations are held for review and are not reversed automatically.',
            'The Work Queue has three tabs: All Jobs, Automated POS Sync and Manual Imports. Users see automatic batches only for the stores assigned to them.',
            'The Missing BOM report covers up to 31 days (the last 7 by default), can be filtered by store or POS code, and exports to CSV.',
            'Posting happens shortly after the POS data arrives. It is not instant at checkout.',
        ],
        affects: 'Store users, inventory analysts and anyone who uploaded sales files.',
    },
    {
        date: '2026-09-20',
        module: 'Month End Count',
        type: 'improved',
        title: 'The count adjustment is now based on the real stock balance',
        summary:
            'At final approval, the system compared the count with the Current SOH printed on the template when it was downloaded, which could be out of date. Example: a store counted 8, the template said 57, so the system deducted 49, although the real balance was 4 and the adjustment should have been +4.',
        rules: [
            'At Level 2 approval the adjustment is the approved count minus the stock balance at that moment, taken from the stock history.',
            'The adjustment is dated on the approval date, as before.',
            'The Current SOH on the template comes from the same stock history.',
            'Approval is refused when an item has no clear stock record or its units do not match, instead of marking it approved without adjusting stock.',
            'Approving the same count twice cannot post the adjustment twice, and an older count cannot overwrite a later approved count.',
            'Tools were added to correct past adjustments. They show a preview first, keep the original records, add correcting entries, and are run by support.',
        ],
        affects: 'Level 2 approvers and inventory analysts.',
    },

    // ---------------------------------------------------------------- September 18, 2026
    {
        date: '2026-09-18',
        module: 'Inbound Orders (Receiving)',
        type: 'new',
        title: '"Add Unlisted Item": record an item that was delivered but not on the order',
        summary:
            'When a delivery arrived with an item that was never ordered (a substitute, a bonus, or simply an extra), there was no way to record it, so it never reached stock. The order\'s receiving page now has an "Add Unlisted Item" button for it.',
        steps: [
            'Open the order from Inbound Orders.',
            'Make sure the order has its delivery receipt and an image attached. The button stays locked until both are there.',
            'Click "Add Unlisted Item" beside Confirm Receive.',
            'Search and pick the item. The list shows the items of the order\'s supplier that are not already on the order.',
            'Enter the Quantity Received. The unit shown beside it is the supplier item\'s unit.',
            'Enter the Expiry Date if the item has one. Leave it blank for non-perishables.',
            'Give the Reason. You can pick a ready-made one ("Delivered but not ordered", "Substitute for an ordered item", "Bonus / free goods") or type your own.',
            'Save. The item is added to the order\'s Receiving History.',
            'Click Confirm Receive to post it to stock, the same as any other received line.',
        ],
        rules: [
            'The item must be in the item list of the order\'s supplier. An item of another supplier cannot be added.',
            'The item must not already be on the order. If it is, record the delivered quantity on its existing line instead.',
            'The item must have its unit set up in the SAP masterfile, otherwise the quantity cannot be converted to stock and the item is refused.',
            'Quantity Received is required and must be more than zero.',
            'Reason is required.',
            'Expiry Date is optional. When given, it must be a future date.',
            'The order needs a delivery receipt and an image attachment before an unlisted item can be added.',
            'An unlisted item can be added until the end of the third day after the delivery date, even after Confirm Receive was already done. Confirm Receive comes back for the new line.',
            'The cost is taken from the supplier\'s item list. It is not typed in.',
            'The line is saved with an ordered quantity of zero, which marks it as "arrived but never ordered" for reporting.',
            'The button does not appear when the supplier has no other items to add.',
        ],
        affects: 'Store users who receive deliveries.',
    },
    {
        date: '2026-09-18',
        module: 'Inbound Orders (Receiving)',
        type: 'improved',
        title: 'Receive as soon as the order is approved, with proof of delivery and a 3-day correction window',
        summary:
            'An approved order could not be received until the commissary committed it. Receiving now starts from approval, and the proof-of-delivery rule is enforced on every way of recording a receipt.',
        steps: [
            'Once an order is approved it appears in Inbound Orders, under the COMMITED tab, ready to be received.',
            'Attach the delivery receipt and at least one image.',
            'Record the quantity received on each line.',
            'Click Confirm Receive to post the received quantities to stock.',
            'Corrections can be made for three days after the delivery date.',
        ],
        rules: [
            'Approved, partially committed and committed orders are all ready to receive.',
            'No received quantity can be recorded until the order has a delivery receipt and an image attached. This used to be checked only by the Confirm Receive button, so it could be skipped by editing line by line.',
            'Received quantities can be corrected until the end of the third day after the delivery date. After that the page shows that the 3-day window has closed, and differences are handled through SOH Adjustment, which has its own approval.',
            'Once receiving has started on an order, its items can no longer be changed from Mass Orders.',
        ],
        affects: 'Store users who receive deliveries, and commissary staff.',
    },
    {
        date: '2026-09-18',
        module: 'Reports',
        type: 'improved',
        title: 'Report dates follow Philippine time',
        summary:
            'Reports and their Excel exports stamped the date and set their default date range from a clock eight hours behind Manila. In the morning, reports showed yesterday\'s date and defaulted to yesterday. All of them now use Philippine time.',
        affects: 'Everyone who runs or exports reports.',
    },
    {
        date: '2026-09-18',
        module: 'Inventory Movement Report',
        type: 'new',
        title: 'Excel export',
        summary:
            'The report can now be downloaded as an Excel file, using the same filters and showing the same figures as the screen.',
        affects: 'Finance and inventory analysts.',
    },
    {
        date: '2026-09-18',
        module: 'Inventory Movement Report',
        type: 'improved',
        title: 'Sales are counted on the date of sale, not the upload date',
        summary:
            'Sales were placed on the day the POS file was uploaded. A day\'s file is usually uploaded the next day, and one upload often carries several sales dates, so sales landed in the wrong period.',
        rules: [
            'A sale belongs to the date it was made at the POS.',
            'The From and To dates of the report are inclusive.',
        ],
        affects: 'Finance and inventory analysts.',
    },
];
