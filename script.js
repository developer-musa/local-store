// JavaScript for Irshad Super Store Inventory & POS System

document.addEventListener("DOMContentLoaded", function () {

    // ==========================================
    // 1. Add / Edit Product Form Validation & Image Preview
    // ==========================================
    const imageInput = document.getElementById("product_image");
    const imagePreviewWrapper = document.getElementById("imagePreviewWrapper");
    const imagePreview = document.getElementById("imagePreview");
    const fileNameDisplay = document.getElementById("fileNameDisplay");
    const removeImageBtn = document.getElementById("removeImageBtn");

    if (imageInput && imagePreview && imagePreviewWrapper) {
        imageInput.addEventListener("change", function () {
            const file = this.files[0];
            if (file) {
                const allowedTypes = ["image/jpeg", "image/png", "image/webp", "image/jpg"];
                const fileExt = file.name.split('.').pop().toLowerCase();
                const allowedExts = ["jpg", "jpeg", "png", "webp"];

                if (!allowedTypes.includes(file.type) && !allowedExts.includes(fileExt)) {
                    alert("Please select a valid image file (JPG, JPEG, PNG, WEBP).");
                    this.value = "";
                    imagePreviewWrapper.style.display = "none";
                    if (fileNameDisplay) fileNameDisplay.textContent = "";
                    return;
                }

                const maxSize = 5 * 1024 * 1024;
                if (file.size > maxSize) {
                    alert("File size exceeds 5MB limit. Please choose a smaller image.");
                    this.value = "";
                    imagePreviewWrapper.style.display = "none";
                    if (fileNameDisplay) fileNameDisplay.textContent = "";
                    return;
                }

                const reader = new FileReader();
                reader.onload = function (e) {
                    imagePreview.src = e.target.result;
                    imagePreviewWrapper.style.display = "block";
                    if (fileNameDisplay) {
                        fileNameDisplay.textContent = file.name + " (" + (file.size / 1024).toFixed(1) + " KB)";
                    }
                };
                reader.readAsDataURL(file);
            } else {
                imagePreview.src = "#";
                imagePreviewWrapper.style.display = "none";
                if (fileNameDisplay) fileNameDisplay.textContent = "";
            }
        });

        if (removeImageBtn) {
            removeImageBtn.addEventListener("click", function () {
                imageInput.value = "";
                imagePreview.src = "#";
                imagePreviewWrapper.style.display = "none";
                if (fileNameDisplay) fileNameDisplay.textContent = "";
            });
        }
    }

    const productForm = document.getElementById("productForm");
    if (productForm) {
        productForm.addEventListener("submit", function (e) {
            const nameInput = document.getElementById("name");
            const barcodeInput = document.getElementById("barcode");
            const buyingPriceInput = document.getElementById("buying_price");
            const salePriceInput = document.getElementById("sale_price");
            const quantityInput = document.getElementById("quantity");

            const name = nameInput ? nameInput.value.trim() : "";
            const barcode = barcodeInput ? barcodeInput.value.trim() : "";
            const buyingPrice = buyingPriceInput ? parseFloat(buyingPriceInput.value) : NaN;
            const salePrice = salePriceInput ? parseFloat(salePriceInput.value) : NaN;
            const quantity = quantityInput ? parseInt(quantityInput.value, 10) : NaN;

            if (!name) {
                alert("Product Name is required.");
                if (nameInput) nameInput.focus();
                e.preventDefault();
                return;
            }

            if (!barcode) {
                alert("Barcode is required. Please scan or enter product barcode.");
                if (barcodeInput) barcodeInput.focus();
                e.preventDefault();
                return;
            }

            if (isNaN(buyingPrice) || buyingPrice < 0) {
                alert("Please enter a valid Buying Price in PKR (0 or greater).");
                if (buyingPriceInput) buyingPriceInput.focus();
                e.preventDefault();
                return;
            }

            if (isNaN(salePrice) || salePrice < 0) {
                alert("Please enter a valid Sale Price in PKR (0 or greater).");
                if (salePriceInput) salePriceInput.focus();
                e.preventDefault();
                return;
            }

            if (isNaN(quantity) || quantity < 0) {
                alert("Please enter a valid Quantity (0 or greater integer).");
                if (quantityInput) quantityInput.focus();
                e.preventDefault();
                return;
            }
        });
    }

    // Helper: Format PKR Currency
    function formatPKR(amount) {
        return "Rs " + parseFloat(amount || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    // Helper: Escape HTML
    function escapeHtml(text) {
        if (!text) return "";
        const div = document.createElement("div");
        div.textContent = text;
        return div.innerHTML;
    }

    // ==========================================
    // 2. CURRENT SALE (POS) DEDICATED LOGIC
    // ==========================================
    const posSearchInput = document.getElementById("posProductSearchInput");
    const posClearSearchBtn = document.getElementById("posClearSearchBtn");
    const posSearchResultsContainer = document.getElementById("posSearchResultsContainer");
    const posSearchResultsGrid = document.getElementById("posSearchResultsGrid");
    const posSearchAlert = document.getElementById("posSearchAlert");

    const posTableBody = document.getElementById("posTableBody");
    const posItemCountBadge = document.getElementById("posItemCountBadge");
    const btnClearCurrentSale = document.getElementById("btnClearCurrentSale");
    const btnPosCompleteSale = document.getElementById("btnPosCompleteSale");

    const posSubTotalDisplay = document.getElementById("posSubTotalDisplay");
    const posDiscountInput = document.getElementById("posDiscountInput");
    const posGrandTotalDisplay = document.getElementById("posGrandTotalDisplay");
    const posPaidInput = document.getElementById("posPaidInput");
    const posDueDisplay = document.getElementById("posDueDisplay");

    const radioCashSale = document.getElementById("radioCashSale");
    const radioCreditSale = document.getElementById("radioCreditSale");
    const lblCashSale = document.getElementById("lblCashSale");
    const lblCreditSale = document.getElementById("lblCreditSale");
    const posCustomerName = document.getElementById("posCustomerName");
    const posCustomerPhone = document.getElementById("posCustomerPhone");
    const posCustomerAddress = document.getElementById("posCustomerAddress");
    const posCustReq = document.getElementById("posCustReq");
    const creditNoticeBanner = document.getElementById("creditNoticeBanner");

    // Modal elements for receipt
    const billModal = document.getElementById("billModal");
    const closeBillModalBtn = document.getElementById("closeBillModalBtn");
    const closeBillBtn = document.getElementById("closeBillBtn");
    const btnPrintBillAction = document.getElementById("btnPrintBillAction");
    const billCustomerName = document.getElementById("billCustomerName");
    const billCustomerPhone = document.getElementById("billCustomerPhone");
    const billCustomerAddress = document.getElementById("billCustomerAddress");
    const billPhoneRow = document.getElementById("billPhoneRow");
    const billAddressRow = document.getElementById("billAddressRow");
    const billDateDisplay = document.getElementById("billDateDisplay");
    const billInvoiceId = document.getElementById("billInvoiceId");
    const billPaymentType = document.getElementById("billPaymentType");
    const billTableBody = document.getElementById("billTableBody");
    const billSubTotal = document.getElementById("billSubTotal");
    const billDiscountRow = document.getElementById("billDiscountRow");
    const billDiscount = document.getElementById("billDiscount");
    const billGrandTotal = document.getElementById("billGrandTotal");
    const billPaidRow = document.getElementById("billPaidRow");
    const billPaid = document.getElementById("billPaid");
    const billDueRow = document.getElementById("billDueRow");
    const billDue = document.getElementById("billDue");

    // Sales Cart: Array of { id, name, barcode, price, availableQty, qty }
    let posCart = [];
    let searchDebounceTimer = null;

    // Bill Search & Edit Mode Elements
    const posBillSearchInput = document.getElementById("posBillSearchInput");
    const posClearBillSearchBtn = document.getElementById("posClearBillSearchBtn");
    const btnSearchBillSubmit = document.getElementById("btnSearchBillSubmit");
    const posBillSearchResultsContainer = document.getElementById("posBillSearchResultsContainer");
    const posBillSearchResultsList = document.getElementById("posBillSearchResultsList");
    const posActiveBillBanner = document.getElementById("posActiveBillBanner");
    const activeBillNumberBadge = document.getElementById("activeBillNumberBadge");
    const activeBillAgeBadge = document.getElementById("activeBillAgeBadge");
    const btnCancelBillEdit = document.getElementById("btnCancelBillEdit");

    // Bill Edit State
    let currentEditingInvoice = null;
    let currentEditingSaleDate = null;
    let billSearchDebounceTimer = null;

    function cancelBillEditState() {
        currentEditingInvoice = null;
        currentEditingSaleDate = null;
        if (posActiveBillBanner) posActiveBillBanner.style.display = "none";
        if (posBillSearchInput) posBillSearchInput.value = "";
        if (posClearBillSearchBtn) posClearBillSearchBtn.style.display = "none";
        if (posBillSearchResultsContainer) posBillSearchResultsContainer.style.display = "none";
        if (btnPosCompleteSale) {
            btnPosCompleteSale.innerHTML = '<span>✓ Complete Sale</span>';
            btnPosCompleteSale.style.background = 'linear-gradient(135deg, #059669 0%, #047857 100%)';
        }
    }

    function showPosAlert(msg, isSuccess = true) {
        if (!posSearchAlert) return;
        posSearchAlert.textContent = msg;
        posSearchAlert.style.display = "block";
        if (isSuccess) {
            posSearchAlert.style.background = "#dcfce7";
            posSearchAlert.style.color = "#166534";
            posSearchAlert.style.border = "1px solid #bbf7d0";
        } else {
            posSearchAlert.style.background = "#fee2e2";
            posSearchAlert.style.color = "#991b1b";
            posSearchAlert.style.border = "1px solid #fecaca";
        }
        setTimeout(() => {
            if (posSearchAlert) posSearchAlert.style.display = "none";
        }, 3500);
    }

    // Function: Add Product to Current Sale with Stock Validation
    function addProductToSale(product) {
        if (!product) return;

        const id = parseInt(product.id, 10);
        const name = product.name;
        const barcode = product.barcode || '';
        const price = parseFloat(product.sale_price) || 0;
        const availableQty = parseInt(product.quantity, 10) || 0;

        // 1. Check Out of Stock
        if (availableQty <= 0) {
            showPosAlert(`❌ Out of Stock: "${name}" has 0 available units. Cannot add to sale.`, false);
            return;
        }

        // 2. Check if already in cart
        const existingItem = posCart.find(i => i.id === id);
        if (existingItem) {
            const maxStock = existingItem.availableQty || availableQty;
            if (existingItem.qty + 1 > maxStock) {
                showPosAlert(`⚠️ Insufficient Stock: Maximum available stock (${maxStock} units) reached for "${name}".`, false);
                return;
            } else {
                existingItem.qty += 1;
                showPosAlert(`✅ Increased "${name}" quantity to ${existingItem.qty} (Stock: ${maxStock}).`, true);
            }
        } else {
            posCart.push({
                id: id,
                name: name,
                barcode: barcode,
                price: price,
                availableQty: availableQty,
                qty: 1
            });
            showPosAlert(`✅ Added "${name}" to Current Sale.`, true);
        }

        renderPosTable();

        // Clear search input & hide results
        if (posSearchInput) {
            posSearchInput.value = "";
            posSearchInput.focus();
        }
        if (posSearchResultsContainer) {
            posSearchResultsContainer.style.display = "none";
        }
        if (posClearSearchBtn) {
            posClearSearchBtn.style.display = "none";
        }
    }

    // Function: Render Current Sale Table and Calculations
    function renderPosTable() {
        if (!posTableBody) return;

        if (posCart.length === 0) {
            posTableBody.innerHTML = `
                <tr id="emptyPosRow">
                    <td colspan="6" style="text-align: center; padding: 3rem 1rem; color: #64748b;">
                        <div style="font-size: 2.5rem; margin-bottom: 8px;">🛒</div>
                        <h4 style="color: #1e293b; font-weight: 700; margin-bottom: 4px;">No products added to current sale</h4>
                        <p style="font-size: 0.875rem; margin: 0;">Use the search bar above to find and add products to this sale.</p>
                    </td>
                </tr>
            `;
            if (posItemCountBadge) posItemCountBadge.textContent = "0 items";
            if (btnClearCurrentSale) btnClearCurrentSale.style.display = "none";
            if (btnPosCompleteSale) btnPosCompleteSale.disabled = true;

            recalculateSummary();
            return;
        }

        let totalUnits = 0;
        let rowsHtml = "";

        posCart.forEach((item, index) => {
            const lineTotal = item.price * item.qty;
            totalUnits += item.qty;

            rowsHtml += `
                <tr data-id="${item.id}">
                    <td>
                        <strong style="color: #0f172a; font-size: 0.95rem;">${escapeHtml(item.name)}</strong>
                        <div style="font-size: 0.775rem; color: #64748b;">Available Stock: <span style="font-weight: 700; color: ${item.availableQty <= 3 ? '#dc2626' : '#059669'};">${item.availableQty} units</span></div>
                    </td>
                    <td>
                        <span style="font-family: monospace; font-weight: 700; background: #f1f5f9; padding: 2px 6px; border-radius: 4px; font-size: 0.825rem; color: #1e293b;">
                            ${escapeHtml(item.barcode || 'N/A')}
                        </span>
                    </td>
                    <td style="text-align: right; font-weight: 600; color: #334155;">
                        ${formatPKR(item.price)}
                    </td>
                    <td style="text-align: center;">
                        <div class="qty-control-group">
                            <button type="button" class="qty-step-btn btn-qty-minus" data-id="${item.id}" data-index="${index}">−</button>
                            <input 
                                type="number" 
                                class="pos-qty-input" 
                                data-id="${item.id}" 
                                data-index="${index}" 
                                min="1" 
                                max="${item.availableQty}" 
                                value="${item.qty}"
                            >
                            <button type="button" class="qty-step-btn btn-qty-plus" data-id="${item.id}" data-index="${index}">+</button>
                        </div>
                    </td>
                    <td style="text-align: right; font-weight: 700; color: #047857; font-size: 1rem;">
                        ${formatPKR(lineTotal)}
                    </td>
                    <td style="text-align: center;">
                        <button type="button" class="btn-pos-remove" data-id="${item.id}">
                            Remove
                        </button>
                    </td>
                </tr>
            `;
        });

        posTableBody.innerHTML = rowsHtml;
        if (posItemCountBadge) posItemCountBadge.textContent = totalUnits + " unit" + (totalUnits === 1 ? "" : "s") + " (" + posCart.length + " item" + (posCart.length === 1 ? "" : "s") + ")";
        if (btnClearCurrentSale) btnClearCurrentSale.style.display = "inline-block";
        if (btnPosCompleteSale) btnPosCompleteSale.disabled = false;

        attachPosTableEvents();
        recalculateSummary();
    }

    // Function: Attach events to Quantity & Remove controls
    function attachPosTableEvents() {
        // Step Minus
        document.querySelectorAll(".btn-qty-minus").forEach(btn => {
            btn.addEventListener("click", function () {
                const id = parseInt(this.getAttribute("data-id"), 10);
                const item = posCart.find(i => i.id === id);
                if (item) {
                    if (item.qty > 1) {
                        item.qty -= 1;
                        renderPosTable();
                    } else {
                        // If 1, ask or remove
                        if (confirm(`Remove "${item.name}" from current sale?`)) {
                            posCart = posCart.filter(i => i.id !== id);
                            renderPosTable();
                        }
                    }
                }
            });
        });

        // Step Plus
        document.querySelectorAll(".btn-qty-plus").forEach(btn => {
            btn.addEventListener("click", function () {
                const id = parseInt(this.getAttribute("data-id"), 10);
                const item = posCart.find(i => i.id === id);
                if (item) {
                    if (item.qty + 1 > item.availableQty) {
                        alert(`Insufficient Stock: Only ${item.availableQty} units available for "${item.name}".`);
                    } else {
                        item.qty += 1;
                        renderPosTable();
                    }
                }
            });
        });

        // Direct Qty Input
        document.querySelectorAll(".pos-qty-input").forEach(input => {
            input.addEventListener("change", function () {
                const id = parseInt(this.getAttribute("data-id"), 10);
                let newQty = parseInt(this.value, 10);
                const item = posCart.find(i => i.id === id);

                if (item) {
                    if (isNaN(newQty) || newQty < 1) {
                        alert("Quantity must be at least 1 unit.");
                        newQty = 1;
                    } else if (newQty > item.availableQty) {
                        alert(`Insufficient Stock: Cannot exceed available stock of ${item.availableQty} units for "${item.name}".`);
                        newQty = item.availableQty;
                    }

                    item.qty = newQty;
                    this.value = newQty;
                    renderPosTable();
                }
            });
        });

        // Remove Button
        document.querySelectorAll(".btn-pos-remove").forEach(btn => {
            btn.addEventListener("click", function () {
                const id = parseInt(this.getAttribute("data-id"), 10);
                posCart = posCart.filter(i => i.id !== id);
                renderPosTable();
            });
        });
    }

    // Function: Recalculate SubTotal, Discount, Grand Total, Paid Amount, Due Amount
    function recalculateSummary() {
        let subTotal = 0;
        posCart.forEach(item => {
            subTotal += (item.price * item.qty);
        });

        if (posSubTotalDisplay) posSubTotalDisplay.textContent = formatPKR(subTotal);

        let discount = posDiscountInput ? (parseFloat(posDiscountInput.value) || 0) : 0;
        if (discount < 0) {
            discount = 0;
            if (posDiscountInput) posDiscountInput.value = "0.00";
        }
        if (discount > subTotal) {
            discount = subTotal;
            if (posDiscountInput) posDiscountInput.value = subTotal.toFixed(2);
        }

        const grandTotal = Math.max(0, subTotal - discount);
        if (posGrandTotalDisplay) posGrandTotalDisplay.textContent = formatPKR(grandTotal);

        const isCash = radioCashSale ? radioCashSale.checked : true;

        let paidAmount = 0;
        if (isCash) {
            paidAmount = grandTotal;
            if (posPaidInput) posPaidInput.value = grandTotal.toFixed(2);
        } else {
            paidAmount = posPaidInput ? (parseFloat(posPaidInput.value) || 0) : 0;
            if (paidAmount < 0) paidAmount = 0;
        }

        const dueAmount = Math.max(0, grandTotal - paidAmount);
        if (posDueDisplay) {
            posDueDisplay.textContent = formatPKR(dueAmount);
            posDueDisplay.style.color = dueAmount > 0 ? "#dc2626" : "#059669";
        }
    }

    // Event listeners for Summary inputs
    if (posDiscountInput) {
        posDiscountInput.addEventListener("input", recalculateSummary);
    }
    if (posPaidInput) {
        posPaidInput.addEventListener("input", function () {
            let paid = parseFloat(this.value) || 0;
            let subTotal = 0;
            posCart.forEach(item => { subTotal += (item.price * item.qty); });
            let discount = posDiscountInput ? (parseFloat(posDiscountInput.value) || 0) : 0;
            let grandTotal = Math.max(0, subTotal - discount);

            let due = Math.max(0, grandTotal - paid);
            if (posDueDisplay) {
                posDueDisplay.textContent = formatPKR(due);
                posDueDisplay.style.color = due > 0 ? "#dc2626" : "#059669";
            }
        });
    }

    // Payment Type Toggle Handling
    if (lblCashSale && lblCreditSale && radioCashSale && radioCreditSale) {
        lblCashSale.addEventListener("click", function () {
            radioCashSale.checked = true;
            lblCashSale.style.background = "#ffffff";
            lblCashSale.style.color = "#059669";
            lblCashSale.style.boxShadow = "0 1px 4px rgba(0,0,0,0.1)";

            lblCreditSale.style.background = "transparent";
            lblCreditSale.style.color = "#64748b";
            lblCreditSale.style.boxShadow = "none";

            if (posCustReq) posCustReq.style.display = "none";
            if (creditNoticeBanner) creditNoticeBanner.style.display = "none";
            recalculateSummary();
        });

        lblCreditSale.addEventListener("click", function () {
            radioCreditSale.checked = true;
            lblCreditSale.style.background = "#ffffff";
            lblCreditSale.style.color = "#dc2626";
            lblCreditSale.style.boxShadow = "0 1px 4px rgba(0,0,0,0.1)";

            lblCashSale.style.background = "transparent";
            lblCashSale.style.color = "#64748b";
            lblCashSale.style.boxShadow = "none";

            if (posCustReq) posCustReq.style.display = "inline";
            if (creditNoticeBanner) creditNoticeBanner.style.display = "block";

            if (posPaidInput) posPaidInput.value = "0.00";
            recalculateSummary();

            if (posCustomerName && !posCustomerName.value.trim()) {
                posCustomerName.focus();
            }
        });
    }

    // Customer Datalist Autocomplete
    if (posCustomerName) {
        posCustomerName.addEventListener("input", function () {
            const val = this.value.trim().toLowerCase();
            const datalist = document.getElementById("posCustomerDatalist");
            if (datalist && val) {
                const options = datalist.querySelectorAll("option");
                for (let opt of options) {
                    if (opt.value.toLowerCase() === val) {
                        const phone = opt.getAttribute("data-phone");
                        const addr = opt.getAttribute("data-address");
                        if (posCustomerPhone && phone) posCustomerPhone.value = phone;
                        if (posCustomerAddress && addr) posCustomerAddress.value = addr;
                        break;
                    }
                }
            }
        });
    }

    // Clear Current Sale Table
    if (btnClearCurrentSale) {
        btnClearCurrentSale.addEventListener("click", function () {
            if (confirm("Are you sure you want to clear all items from the current sale?")) {
                posCart = [];
                renderPosTable();
                if (posDiscountInput) posDiscountInput.value = "0.00";
                if (posCustomerName) posCustomerName.value = "";
                if (posCustomerPhone) posCustomerPhone.value = "";
                if (posCustomerAddress) posCustomerAddress.value = "";
            }
        });
    }

    // ==========================================
    // 3. SEARCH PRODUCTS AJAX & LIVE MATCHING
    // ==========================================
    if (posSearchInput) {
        function performLiveSearch() {
            const query = posSearchInput.value.trim();

            if (posClearSearchBtn) {
                posClearSearchBtn.style.display = query.length > 0 ? "inline-block" : "none";
            }

            if (!query) {
                if (posSearchResultsContainer) posSearchResultsContainer.style.display = "none";
                if (posSearchResultsGrid) posSearchResultsGrid.innerHTML = "";
                return;
            }

            fetch("search_products.php?q=" + encodeURIComponent(query))
                .then(res => res.json())
                .then(products => {
                    if (!posSearchResultsGrid || !posSearchResultsContainer) return;

                    if (!Array.isArray(products) || products.length === 0) {
                        posSearchResultsGrid.innerHTML = `
                            <div style="grid-column: 1 / -1; padding: 1.5rem; text-align: center; color: #64748b;">
                                <div style="font-size: 1.75rem; margin-bottom: 4px;">🔍</div>
                                <strong>No products found matching "${escapeHtml(query)}"</strong>
                                <p style="font-size: 0.8rem; margin: 4px 0 0 0;">Check spelling or try a different search term or barcode</p>
                            </div>
                        `;
                        posSearchResultsContainer.style.display = "block";
                        return;
                    }

                    let resultsHtml = "";
                    products.forEach(p => {
                        const isOut = (p.quantity <= 0);
                        const isLow = (p.quantity > 0 && p.quantity <= 5);
                        const stockClass = isOut ? 'stock-out' : (isLow ? 'stock-low' : 'stock-in');
                        const stockText = isOut ? 'Out of Stock (0)' : (isLow ? `Low Stock (${p.quantity})` : `In Stock (${p.quantity})`);

                        resultsHtml += `
                            <div class="search-item-card ${isOut ? 'is-out-of-stock' : ''}" 
                                 data-id="${p.id}"
                                 data-name="${escapeHtml(p.name)}"
                                 data-barcode="${escapeHtml(p.barcode || '')}"
                                 data-price="${p.sale_price}"
                                 data-qty="${p.quantity}">
                                <div class="search-item-info">
                                    <div class="search-item-thumb">
                                        ${p.image ? `<img src="${escapeHtml(p.image)}" alt="${escapeHtml(p.name)}">` : `📦`}
                                    </div>
                                    <div class="search-item-details">
                                        <div class="search-item-name">${escapeHtml(p.name)}</div>
                                        <div class="search-item-meta">
                                            ${p.barcode ? `<span class="search-item-barcode">📟 ${escapeHtml(p.barcode)}</span>` : ''}
                                            <span class="search-item-stock ${stockClass}">● ${stockText}</span>
                                        </div>
                                    </div>
                                </div>
                                <div class="search-item-right">
                                    <div class="search-item-price">${formatPKR(p.sale_price)}</div>
                                    <div style="font-size: 0.75rem; color: #3b82f6; font-weight: 600; margin-top: 2px;">
                                        ${isOut ? 'Unavailable' : '+ Add to Sale'}
                                    </div>
                                </div>
                            </div>
                        `;
                    });

                    posSearchResultsGrid.innerHTML = resultsHtml;
                    posSearchResultsContainer.style.display = "block";

                    // Attach click handler to each search result card
                    posSearchResultsGrid.querySelectorAll(".search-item-card").forEach(card => {
                        card.addEventListener("click", function () {
                            const pId = parseInt(this.getAttribute("data-id"), 10);
                            const pName = this.getAttribute("data-name");
                            const pBarcode = this.getAttribute("data-barcode");
                            const pPrice = parseFloat(this.getAttribute("data-price"));
                            const pQty = parseInt(this.getAttribute("data-qty"), 10);

                            addProductToSale({
                                id: pId,
                                name: pName,
                                barcode: pBarcode,
                                sale_price: pPrice,
                                quantity: pQty
                            });
                        });
                    });
                })
                .catch(err => {
                    console.error("Search error:", err);
                });
        }

        posSearchInput.addEventListener("input", function () {
            clearTimeout(searchDebounceTimer);
            searchDebounceTimer = setTimeout(performLiveSearch, 180);
        });

        // Handle Enter key on search input (e.g. barcode scanner automatic return)
        posSearchInput.addEventListener("keydown", function (e) {
            if (e.key === "Enter") {
                e.preventDefault();
                const rawQuery = this.value.trim();
                if (!rawQuery) return;

                // Check if user scanned or typed a Bill Number (starts with INV-)
                if (rawQuery.toUpperCase().startsWith("INV-")) {
                    loadBillToEdit(rawQuery);
                    this.value = "";
                    if (posSearchResultsContainer) posSearchResultsContainer.style.display = "none";
                    return;
                }

                // Check if an exact match exists or fetch immediately
                fetch("search_products.php?q=" + encodeURIComponent(rawQuery))
                    .then(res => res.json())
                    .then(products => {
                        if (Array.isArray(products) && products.length > 0) {
                            // Find exact barcode match or pick first result
                            const exactMatch = products.find(p => p.barcode && p.barcode.toLowerCase() === rawQuery.toLowerCase()) || products[0];
                            addProductToSale(exactMatch);
                        } else {
                            showPosAlert(`❌ No product found for barcode / search "${rawQuery}".`, false);
                        }
                    })
                    .catch(err => console.error(err));
            }
        });

        if (posClearSearchBtn) {
            posClearSearchBtn.addEventListener("click", function () {
                posSearchInput.value = "";
                if (posSearchResultsContainer) posSearchResultsContainer.style.display = "none";
                this.style.display = "none";
                posSearchInput.focus();
            });
        }
    }

    // ==========================================
    // 3.5 BILL SEARCH & EDIT (5-DAY WINDOW)
    // ==========================================
    function performBillSearch(query) {
        if (!posBillSearchResultsList || !posBillSearchResultsContainer) return;

        if (posClearBillSearchBtn) {
            posClearBillSearchBtn.style.display = query.length > 0 ? "inline-block" : "none";
        }

        fetch("search_sale_bills.php?q=" + encodeURIComponent(query))
            .then(res => res.json())
            .then(data => {
                if (!posBillSearchResultsList || !posBillSearchResultsContainer) return;
                const bills = data && data.success ? (data.bills || []) : [];
                renderBillSearchResults(bills);
            })
            .catch(err => {
                console.error("Bill search error:", err);
            });
    }

    function renderBillSearchResults(bills) {
        if (!posBillSearchResultsList || !posBillSearchResultsContainer) return;

        if (!Array.isArray(bills) || bills.length === 0) {
            posBillSearchResultsList.innerHTML = `
                <div style="padding: 1.5rem; text-align: center; color: #64748b;">
                    <div style="font-size: 1.5rem; margin-bottom: 4px;">🔍</div>
                    <strong>No editable bills found within 5 days</strong>
                    <p style="font-size: 0.8rem; margin: 4px 0 0 0;">Only bills from the past 5 days appear in search results.</p>
                </div>
            `;
            posBillSearchResultsContainer.style.display = "block";
            return;
        }

        let html = "";
        bills.forEach(b => {
            const isCredit = (b.payment_type === 'credit');
            html += `
                <div class="pos-bill-item-row" data-invoice="${escapeHtml(b.invoice_number)}" style="padding: 12px 16px; border-bottom: 1px solid #f1f5f9; display: flex; align-items: center; justify-content: space-between; cursor: pointer; transition: background 0.15s; gap: 12px;">
                    <div style="flex: 1; min-width: 0;">
                        <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                            <strong style="color: #2563eb; font-family: monospace; font-size: 1rem;">${escapeHtml(b.invoice_number)}</strong>
                            <span style="font-size: 0.75rem; font-weight: 700; background: ${isCredit ? '#fee2e2' : '#dcfce7'}; color: ${isCredit ? '#dc2626' : '#166534'}; padding: 2px 7px; border-radius: 4px;">
                                ${isCredit ? 'Credit / Khata' : 'Cash'}
                            </span>
                            <span style="font-size: 0.75rem; background: #e0f2fe; color: #0369a1; padding: 2px 7px; border-radius: 4px; font-weight: 600;">
                                ⏱️ ${escapeHtml(b.remaining_text)}
                            </span>
                        </div>
                        <div style="font-size: 0.875rem; color: #334155; margin-top: 3px;">
                            <strong>${escapeHtml(b.customer_name)}</strong>
                            ${b.customer_phone ? `<span style="color: #64748b; font-size: 0.825rem;">(${escapeHtml(b.customer_phone)})</span>` : ''}
                            <span style="color: #94a3b8; font-size: 0.8rem; margin-left: 6px;">• ${escapeHtml(b.formatted_date)}</span>
                        </div>
                    </div>
                    <div style="text-align: right; flex-shrink: 0;">
                        <div style="font-weight: 800; color: #047857; font-size: 1rem;">${formatPKR(b.grand_total)}</div>
                        <div style="font-size: 0.775rem; color: #64748b;">${b.item_count} product${b.item_count === 1 ? '' : 's'}</div>
                        <button type="button" class="btn btn-sm btn-primary" style="margin-top: 4px; padding: 3px 12px; font-size: 0.775rem; font-weight: 700; border-radius: 6px; pointer-events: none;">
                            ✏️ Edit Bill
                        </button>
                    </div>
                </div>
            `;
        });

        posBillSearchResultsList.innerHTML = html;
        posBillSearchResultsContainer.style.display = "block";

        posBillSearchResultsList.querySelectorAll(".pos-bill-item-row").forEach(row => {
            row.addEventListener("click", function () {
                const inv = this.getAttribute("data-invoice");
                if (inv) {
                    loadBillToEdit(inv);
                }
            });
            row.addEventListener("mouseenter", function () {
                this.style.background = "#eff6ff";
            });
            row.addEventListener("mouseleave", function () {
                this.style.background = "transparent";
            });
        });
    }

    function loadBillToEdit(invoiceNumber) {
        if (!invoiceNumber) return;

        showPosAlert(`⏳ Loading Bill #${invoiceNumber}...`, true);

        fetch("get_sale_bill.php?invoice_number=" + encodeURIComponent(invoiceNumber))
            .then(res => res.json())
            .then(data => {
                if (!data || !data.success || !data.bill) {
                    const msg = (data && data.message) ? data.message : `Sale Bill #${invoiceNumber} could not be loaded.`;
                    alert("❌ " + msg);
                    showPosAlert("❌ " + msg, false);
                    return;
                }

                const bill = data.bill;
                currentEditingInvoice = bill.invoice_number;
                currentEditingSaleDate = bill.original_sale_date;

                // Update Active Edit Banner
                if (activeBillNumberBadge) activeBillNumberBadge.textContent = bill.invoice_number;
                if (activeBillAgeBadge) activeBillAgeBadge.textContent = "Sold: " + bill.formatted_date + " (" + bill.remaining_text + ")";
                if (posActiveBillBanner) posActiveBillBanner.style.display = "flex";

                // Update input & hide dropdown
                if (posBillSearchInput) posBillSearchInput.value = bill.invoice_number;
                if (posClearBillSearchBtn) posClearBillSearchBtn.style.display = "inline-block";
                if (posBillSearchResultsContainer) posBillSearchResultsContainer.style.display = "none";

                // Populate Customer details
                if (posCustomerName) posCustomerName.value = bill.customer_name || "";
                if (posCustomerPhone) posCustomerPhone.value = bill.customer_phone || "";
                if (posCustomerAddress) posCustomerAddress.value = bill.customer_address || "";

                // Populate Payment method
                if (bill.payment_type === 'credit') {
                    if (lblCreditSale) lblCreditSale.click();
                    if (posPaidInput) posPaidInput.value = (parseFloat(bill.paid_amount) || 0).toFixed(2);
                } else {
                    if (lblCashSale) lblCashSale.click();
                    if (posPaidInput) posPaidInput.value = (parseFloat(bill.grand_total) || 0).toFixed(2);
                }

                // Populate Discount
                if (posDiscountInput) {
                    posDiscountInput.value = (parseFloat(bill.discount) || 0).toFixed(2);
                }

                // Populate Cart Items
                posCart = [];
                (bill.items || []).forEach(item => {
                    posCart.push({
                        id: parseInt(item.product_id, 10),
                        name: item.name,
                        barcode: item.barcode || '',
                        price: parseFloat(item.sale_price) || 0,
                        availableQty: parseInt(item.availableQty, 10) || parseInt(item.quantity, 10),
                        qty: parseInt(item.quantity, 10)
                    });
                });

                // Render table & summary
                renderPosTable();
                recalculateSummary();

                // Change Complete Button to Update mode
                if (btnPosCompleteSale) {
                    btnPosCompleteSale.innerHTML = '<span>✓ Update &amp; Reprint Bill</span>';
                    btnPosCompleteSale.style.background = 'linear-gradient(135deg, #2563eb 0%, #1d4ed8 100%)';
                }

                showPosAlert(`✅ Loaded Bill #${bill.invoice_number} (${bill.items.length} items). You can now add more products!`, true);

                if (posSearchInput) posSearchInput.focus();
            })
            .catch(err => {
                console.error("Error loading bill:", err);
                alert("❌ Error loading bill: " + err.message);
                showPosAlert("❌ Error loading bill: " + err.message, false);
            });
    }

    if (posBillSearchInput) {
        posBillSearchInput.addEventListener("focus", function () {
            performBillSearch(this.value.trim());
        });

        posBillSearchInput.addEventListener("input", function () {
            const val = this.value.trim();
            if (posClearBillSearchBtn) {
                posClearBillSearchBtn.style.display = val.length > 0 ? "inline-block" : "none";
            }
            clearTimeout(billSearchDebounceTimer);
            billSearchDebounceTimer = setTimeout(() => {
                performBillSearch(val);
            }, 180);
        });

        posBillSearchInput.addEventListener("keydown", function (e) {
            if (e.key === "Enter") {
                e.preventDefault();
                const val = this.value.trim();
                if (val) {
                    loadBillToEdit(val);
                }
            }
        });
    }

    if (btnSearchBillSubmit && posBillSearchInput) {
        btnSearchBillSubmit.addEventListener("click", function () {
            const val = posBillSearchInput.value.trim();
            if (val) {
                loadBillToEdit(val);
            } else {
                performBillSearch("");
            }
        });
    }

    if (posClearBillSearchBtn && posBillSearchInput) {
        posClearBillSearchBtn.addEventListener("click", function () {
            posBillSearchInput.value = "";
            this.style.display = "none";
            if (posBillSearchResultsContainer) posBillSearchResultsContainer.style.display = "none";
            posBillSearchInput.focus();
        });
    }

    if (btnCancelBillEdit) {
        btnCancelBillEdit.addEventListener("click", function () {
            if (confirm("Are you sure you want to cancel editing this bill and start a new sale?")) {
                cancelBillEditState();
                posCart = [];
                renderPosTable();
                if (posDiscountInput) posDiscountInput.value = "0.00";
                if (posCustomerName) posCustomerName.value = "";
                if (posCustomerPhone) posCustomerPhone.value = "";
                if (posCustomerAddress) posCustomerAddress.value = "";
                showPosAlert("Cancelled bill editing. Started a new sale.", true);
            }
        });
    }

    document.addEventListener("click", function (e) {
        if (posBillSearchResultsContainer && !posBillSearchResultsContainer.contains(e.target) && e.target !== posBillSearchInput && e.target !== btnSearchBillSubmit) {
            posBillSearchResultsContainer.style.display = "none";
        }
    });

    // ==========================================
    // 4. COMPLETE SALE SUBMISSION
    // ==========================================
    if (btnPosCompleteSale) {
        btnPosCompleteSale.addEventListener("click", function () {
            if (posCart.length === 0) {
                alert("Please add at least one product to the Current Sale table.");
                return;
            }

            const isCredit = radioCreditSale && radioCreditSale.checked;
            const customerName = posCustomerName ? posCustomerName.value.trim() : "";
            const customerPhone = posCustomerPhone ? posCustomerPhone.value.trim() : "";
            const customerAddress = posCustomerAddress ? posCustomerAddress.value.trim() : "";
            const discount = posDiscountInput ? (parseFloat(posDiscountInput.value) || 0) : 0;
            const paidAmount = posPaidInput ? (parseFloat(posPaidInput.value) || 0) : 0;

            if (isCredit && !customerName) {
                alert("Customer Name is required for Credit / Udhaar (Khata) sales.");
                if (posCustomerName) posCustomerName.focus();
                return;
            }

            btnPosCompleteSale.disabled = true;
            btnPosCompleteSale.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span> Processing Sale...';

            const payload = {
                customer_name: customerName,
                customer_phone: customerPhone,
                customer_address: customerAddress,
                payment_type: isCredit ? "credit" : "cash",
                discount: discount,
                paid_amount: paidAmount,
                editing_invoice: currentEditingInvoice,
                items: posCart.map(item => ({
                    product_id: item.id,
                    quantity: item.qty
                }))
            };

            fetch("process_sale.php", {
                method: "POST",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify(payload)
            })
            .then(async res => {
                const text = await res.text();
                let data = null;
                try {
                    data = JSON.parse(text);
                } catch (e) {
                    throw new Error("Server returned an invalid response: " + text.substring(0, 120));
                }
                if (!res.ok && data && !data.success) {
                    throw new Error(data.message || "Sale failed.");
                }
                return data;
            })
            .then(data => {
                if (data && data.success) {
                    const isEdited = (currentEditingInvoice !== null) || data.is_edited;

                    // Reset Edit Mode State
                    cancelBillEditState();

                    // Reset Current Sale Table
                    posCart = [];
                    renderPosTable();
                    if (posDiscountInput) posDiscountInput.value = "0.00";
                    if (posCustomerName) posCustomerName.value = "";
                    if (posCustomerPhone) posCustomerPhone.value = "";
                    if (posCustomerAddress) posCustomerAddress.value = "";

                    // Alert user
                    alert(`✅ ${isEdited ? 'Sale Bill #' + data.invoice_id + ' Updated & Ready to Reprint!' : 'Sale Completed Successfully!\nInvoice #: ' + data.invoice_id}\nGrand Total: Rs ${parseFloat(data.grand_total).toFixed(2)}`);

                    // Open Printable Bill Modal
                    populateAndOpenBill(data);
                } else {
                    throw new Error((data && data.message) ? data.message : "Sale could not be completed.");
                }
            })
            .catch(err => {
                alert("❌ Sale Error: " + err.message);
                console.error("Sale error:", err);
            })
            .finally(() => {
                if (btnPosCompleteSale) {
                    btnPosCompleteSale.disabled = false;
                    if (currentEditingInvoice) {
                        btnPosCompleteSale.innerHTML = '<span>✓ Update &amp; Reprint Bill</span>';
                        btnPosCompleteSale.style.background = 'linear-gradient(135deg, #2563eb 0%, #1d4ed8 100%)';
                    } else {
                        btnPosCompleteSale.innerHTML = '<span>✓ Complete Sale</span>';
                        btnPosCompleteSale.style.background = 'linear-gradient(135deg, #059669 0%, #047857 100%)';
                    }
                }
            });
        });
    }

    // ==========================================
    // 5. BILL RECEIPT MODAL & PRINTING
    // ==========================================
    function populateAndOpenBill(data) {
        if (!data) return;

        if (billDateDisplay) billDateDisplay.textContent = data.sale_date || "--";
        if (billInvoiceId) billInvoiceId.textContent = "#" + (data.invoice_id || "--");
        if (billPaymentType) {
            billPaymentType.textContent = (data.payment_type === 'credit') ? 'Credit / Udhaar (Khata)' : 'Cash';
            billPaymentType.style.color = (data.payment_type === 'credit') ? '#dc2626' : '#059669';
        }

        if (billCustomerName) {
            billCustomerName.textContent = (data.customer_name && data.customer_name.trim()) ? data.customer_name : "Walk-in Customer";
        }

        if (billCustomerPhone) {
            if (data.customer_phone && data.customer_phone.trim()) {
                billCustomerPhone.textContent = data.customer_phone;
                if (billPhoneRow) billPhoneRow.style.display = "flex";
            } else {
                if (billPhoneRow) billPhoneRow.style.display = "none";
            }
        }

        if (billCustomerAddress) {
            if (data.customer_address && data.customer_address.trim()) {
                billCustomerAddress.textContent = data.customer_address;
                if (billAddressRow) billAddressRow.style.display = "flex";
            } else {
                if (billAddressRow) billAddressRow.style.display = "none";
            }
        }

        if (billTableBody && data.items) {
            let rowsHtml = "";
            data.items.forEach(item => {
                rowsHtml += `
                    <tr>
                        <td><strong>${escapeHtml(item.name)}</strong></td>
                        <td style="text-align: center;">${item.quantity}</td>
                        <td style="text-align: right;">${formatPKR(item.sale_price)}</td>
                        <td style="text-align: right;">${formatPKR(item.total)}</td>
                    </tr>
                `;
            });
            billTableBody.innerHTML = rowsHtml;
        }

        if (billSubTotal) billSubTotal.textContent = formatPKR(data.sub_total || data.grand_total);
        if (billDiscountRow && billDiscount) {
            const discVal = parseFloat(data.discount) || 0;
            if (discVal > 0) {
                billDiscount.textContent = "- " + formatPKR(discVal);
                billDiscountRow.style.setProperty("display", "flex", "important");
                billDiscountRow.classList.remove("d-none");
            } else {
                billDiscount.textContent = "- " + formatPKR(0);
                billDiscountRow.style.setProperty("display", "none", "important");
                billDiscountRow.classList.add("d-none");
            }
        }

        if (billGrandTotal) billGrandTotal.textContent = formatPKR(data.grand_total);

        if (billPaidRow && billPaid) {
            billPaid.textContent = formatPKR(data.paid_amount);
        }
        if (billDueRow && billDue) {
            if (data.due_amount && data.due_amount > 0) {
                billDue.textContent = formatPKR(data.due_amount);
                billDueRow.style.display = "flex";
            } else {
                billDueRow.style.display = "none";
            }
        }

        if (billModal) billModal.classList.add("active");
    }

    function closeBillModal() {
        if (billModal) billModal.classList.remove("active");
    }

    if (closeBillModalBtn) closeBillModalBtn.addEventListener("click", closeBillModal);
    if (closeBillBtn) closeBillBtn.addEventListener("click", closeBillModal);
    if (billModal) {
        billModal.addEventListener("click", function (e) {
            if (e.target === billModal) closeBillModal();
        });
    }

    if (btnPrintBillAction) {
        btnPrintBillAction.addEventListener("click", function () {
            window.print();
        });
    }

    // ==========================================
    // 6. DASHBOARD PROFIT PRIVACY EYE TOGGLES
    // ==========================================
    const todayProfitText = document.getElementById("todayProfitText");
    const todayProfitEyeBtn = document.getElementById("todayProfitEyeBtn");
    const todayProfitEyeIcon = document.getElementById("todayProfitEyeIcon");
    let isTodayProfitVisible = false;

    if (todayProfitEyeBtn && todayProfitText) {
        function toggleTodayProfit(e) {
            if (e) e.preventDefault();
            isTodayProfitVisible = !isTodayProfitVisible;
            const profitStr = todayProfitEyeBtn.getAttribute("data-profit") || "Rs 0.00";
            if (isTodayProfitVisible) {
                todayProfitText.textContent = profitStr;
                if (todayProfitEyeIcon) todayProfitEyeIcon.innerHTML = '<i class="bi bi-eye-slash-fill"></i>';
                todayProfitEyeBtn.setAttribute("title", "Click to hide profit");
            } else {
                todayProfitText.textContent = "••••••";
                if (todayProfitEyeIcon) todayProfitEyeIcon.innerHTML = '<i class="bi bi-eye-fill"></i>';
                todayProfitEyeBtn.setAttribute("title", "Click to view profit");
            }
        }
        todayProfitEyeBtn.addEventListener("click", toggleTodayProfit);
        todayProfitText.addEventListener("click", toggleTodayProfit);
    }

    const weeklyProfitText = document.getElementById("weeklyProfitText");
    const weeklyProfitEyeBtn = document.getElementById("weeklyProfitEyeBtn");
    const weeklyProfitEyeIcon = document.getElementById("weeklyProfitEyeIcon");
    let isWeeklyProfitVisible = false;

    if (weeklyProfitEyeBtn && weeklyProfitText) {
        function toggleWeeklyProfit(e) {
            if (e) e.preventDefault();
            isWeeklyProfitVisible = !isWeeklyProfitVisible;
            const profitStr = weeklyProfitEyeBtn.getAttribute("data-profit") || "Rs 0.00";
            if (isWeeklyProfitVisible) {
                weeklyProfitText.textContent = profitStr;
                if (weeklyProfitEyeIcon) weeklyProfitEyeIcon.innerHTML = '<i class="bi bi-eye-slash-fill"></i>';
                weeklyProfitEyeBtn.setAttribute("title", "Click to hide profit");
            } else {
                weeklyProfitText.textContent = "••••••";
                if (weeklyProfitEyeIcon) weeklyProfitEyeIcon.innerHTML = '<i class="bi bi-eye-fill"></i>';
                weeklyProfitEyeBtn.setAttribute("title", "Click to view profit");
            }
        }
        weeklyProfitEyeBtn.addEventListener("click", toggleWeeklyProfit);
        weeklyProfitText.addEventListener("click", toggleWeeklyProfit);
    }

    // ==========================================
    // 7. DASHBOARD PRODUCT AUTO-SLIDER / CAROUSEL
    // ==========================================
    const sliderViewport = document.getElementById("productSliderViewport");
    const sliderTrack = document.getElementById("productSliderTrack");
    const sliderPrevBtn = document.getElementById("sliderPrevBtn");
    const sliderNextBtn = document.getElementById("sliderNextBtn");
    const sliderDotsContainer = document.getElementById("productSliderDots");

    if (sliderViewport && sliderTrack) {
        const cards = sliderTrack.querySelectorAll(".slider-card");
        const totalCards = cards.length;
        let currentIndex = 0;
        let autoSlideTimer = null;

        function getVisibleCardCount() {
            const width = window.innerWidth;
            if (width > 1100) return 4;
            if (width > 768) return 3;
            if (width > 480) return 2;
            return 1;
        }

        function getMaxIndex() {
            const visible = getVisibleCardCount();
            return Math.max(0, totalCards - visible);
        }

        function renderDots() {
            if (!sliderDotsContainer) return;
            const maxIndex = getMaxIndex();
            if (maxIndex <= 0) {
                sliderDotsContainer.innerHTML = "";
                return;
            }

            let dotsHtml = "";
            const totalDots = maxIndex + 1;
            for (let i = 0; i < totalDots; i++) {
                dotsHtml += `<div class="slider-dot ${i === currentIndex ? 'active' : ''}" data-index="${i}" title="Slide ${i+1}"></div>`;
            }
            sliderDotsContainer.innerHTML = dotsHtml;

            sliderDotsContainer.querySelectorAll(".slider-dot").forEach(dot => {
                dot.addEventListener("click", function () {
                    currentIndex = parseInt(this.getAttribute("data-index"), 10);
                    updateSliderPosition();
                    startAutoSlide();
                });
            });
        }

        function updateSliderPosition() {
            if (totalCards === 0) return;
            const maxIndex = getMaxIndex();
            if (currentIndex > maxIndex) {
                currentIndex = 0;
            }
            if (currentIndex < 0) {
                currentIndex = maxIndex;
            }

            const cardElement = cards[0];
            if (cardElement) {
                const cardWidth = cardElement.offsetWidth;
                const gap = 16;
                const shiftX = currentIndex * (cardWidth + gap);
                sliderTrack.style.transform = `translateX(-${shiftX}px)`;
            }

            if (sliderDotsContainer) {
                const dots = sliderDotsContainer.querySelectorAll(".slider-dot");
                dots.forEach((d, idx) => {
                    if (idx === currentIndex) {
                        d.classList.add("active");
                    } else {
                        d.classList.remove("active");
                    }
                });
            }
        }

        function nextSlide() {
            const maxIndex = getMaxIndex();
            if (currentIndex >= maxIndex) {
                currentIndex = 0; // seamless continuous loop back to first item
            } else {
                currentIndex++;
            }
            updateSliderPosition();
        }

        function prevSlide() {
            const maxIndex = getMaxIndex();
            if (currentIndex <= 0) {
                currentIndex = maxIndex; // loop to last item
            } else {
                currentIndex--;
            }
            updateSliderPosition();
        }

        function startAutoSlide() {
            stopAutoSlide();
            if (totalCards > getVisibleCardCount()) {
                autoSlideTimer = setInterval(nextSlide, 5000); // exactly 5 seconds
            }
        }

        function stopAutoSlide() {
            if (autoSlideTimer) {
                clearInterval(autoSlideTimer);
                autoSlideTimer = null;
            }
        }

        // Navigation button events
        if (sliderNextBtn) {
            sliderNextBtn.addEventListener("click", function () {
                nextSlide();
                startAutoSlide();
            });
        }

        if (sliderPrevBtn) {
            sliderPrevBtn.addEventListener("click", function () {
                prevSlide();
                startAutoSlide();
            });
        }

        // Hover pause and resume
        sliderViewport.addEventListener("mouseenter", stopAutoSlide);
        sliderViewport.addEventListener("mouseleave", startAutoSlide);

        // Window resize recalculation
        let resizeDebounce = null;
        window.addEventListener("resize", function () {
            clearTimeout(resizeDebounce);
            resizeDebounce = setTimeout(() => {
                renderDots();
                updateSliderPosition();
                startAutoSlide();
            }, 150);
        });

        // Initialize slider on load
        renderDots();
        updateSliderPosition();
        startAutoSlide();
    }

    // Auto-load bill if requested via URL parameter or initial bill setting
    const autoEditBill = (typeof window.INITIAL_EDIT_BILL !== 'undefined' && window.INITIAL_EDIT_BILL) 
        ? window.INITIAL_EDIT_BILL 
        : (new URLSearchParams(window.location.search).get('bill') || new URLSearchParams(window.location.search).get('invoice'));
    if (autoEditBill && autoEditBill.trim()) {
        setTimeout(() => {
            if (typeof loadBillToEdit === 'function') {
                loadBillToEdit(autoEditBill.trim());
            }
        }, 150);
    }

});
