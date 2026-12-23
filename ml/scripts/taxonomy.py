"""EcoCycle's labels and how every source dataset's labels map onto them.

Categories (classifier) are the nine STEP 07 waste categories, by slug.
Items (detector) are things the detector draws boxes around; each item belongs
to exactly one category, so a detection can be turned into a category too.
"""

CATEGORIES = ["construction", "e-waste", "general-waste", "glass", "hazardous", "metal", "organic", "paper", "plastic"]

# Detector items -> category. Order defines the YOLO class ids.
ITEMS = {
    "plastic_bottle": "plastic",
    "plastic_bag": "plastic",
    "plastic_other": "plastic",
    "metal": "metal",
    "glass": "glass",
    "paper": "paper",
    "organic": "organic",
    "battery": "hazardous",
    "medical_waste": "hazardous",
    "light_bulb": "hazardous",
    "electronics": "e-waste",
    "circuit_board": "e-waste",
    "rubble": "construction",
    "wood": "construction",
    "construction_other": "construction",
    "general_trash": "general-waste",
}
ITEM_NAMES = list(ITEMS)

# --- whole-image classification sources: folder/class name -> category ---------

TRASHNET = {"cardboard": "paper", "paper": "paper", "glass": "glass", "metal": "metal", "plastic": "plastic", "trash": "general-waste"}

DHAKA = {"glass": "glass", "leather": "general-waste", "organic": "organic", "paper": "paper", "plastic": "plastic"}

BDWASTE = {
    # digestible
    "banana peel": "organic", "egg shell": "organic", "fish ash": "organic", "lemon peel": "organic", "mango peel": "organic",
    "potato peel": "organic", "rice": "organic", "shell of malta": "organic", "sugarcane husk": "organic",
    "coffee cup": "paper", "paper": "paper",
    # indigestible
    "bottle": "plastic", "cane": "metal", "chips packet": "general-waste", "empty medicine packet": "hazardous",
    "glass": "glass", "glaves": "general-waste", "mask": "general-waste", "pastic": "plastic", "polythene": "plastic",
    "wire": "e-waste",
}

# --- detection sources: label -> item --------------------------------------------

BD_EWASTE = {
    "Battery_Waste": "battery", "Glass_Waste": "glass", "Keyboard": "electronics", "Light_Bulb": "light_bulb",
    "Medical_Waste": "medical_waste", "Metal_Waste": "metal", "Mobile": "electronics", "Mouse": "electronics",
    "Organic_Waste": "organic", "PCB": "circuit_board", "Paper_Waste": "paper", "Plastic_Waste": "plastic_other",
}

BWISD = {
    "Glass": "glass", "Metal": "metal", "Non-Woven-Shopping-Bag": "plastic_bag", "Paper": "paper",
    "Paperboard": "paper", "Plastic": "plastic_other",
}

CODD = {
    "brick": "rubble", "concrete": "rubble", "tile": "rubble", "stone": "rubble", "gypsum_board": "construction_other",
    "foam": "construction_other", "pipes": "construction_other", "wood": "wood", "plastic": "plastic_other",
    "general_w": "general_trash",
}


def taco_item(name: str, supercategory: str) -> str | None:
    """Maps one of TACO's 60 litter categories to an EcoCycle item."""
    n, s = name.lower(), supercategory.lower()
    if "battery" in n:
        return "battery"
    if "glass" in n:
        return "glass"
    if s in {"can", "scrap metal", "pop tab", "aluminium foil"} or "metal" in n or "aerosol" in n or "drink can" in n:
        return "metal"
    if s == "food waste":
        return "organic"
    if n in {"crisp packet", "tissues"} or s in {"cigarette", "styrofoam piece", "unlabeled litter", "shoe", "rope & strings", "blister pack"} or "foam" in n:
        return "general_trash"
    if s in {"paper", "paper bag", "carton"} or "paper" in n or "carton" in n or "cardboard" in n or "pizza box" in n:
        return "paper"
    if "plastic bottle" in n:
        return "plastic_bottle"
    if s == "plastic bag & wrapper" or "film" in n or "bag" in n:
        return "plastic_bag"
    if "plastic" in n or s in {"plastic container", "plastic utensils", "plastic glooves", "straw", "lid", "bottle cap", "cup", "squeezable tube", "other plastic", "bottle"}:
        return "plastic_other"
    return None
