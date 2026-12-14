"""Typed settings shared by Open Notebook's quiz Profiles and generation route."""

from typing import Literal

from pydantic import BaseModel, ConfigDict, Field, model_validator

QuestionType = Literal["multichoice", "truefalse", "shortanswer", "essay", "match", "ordering"]
Difficulty = Literal["easy", "standard", "analytical"]
Language = Literal["fa", "en"]
QUESTION_TYPES = ["multichoice", "truefalse", "shortanswer", "essay", "match", "ordering"]


class QuizOptions(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)
    count: int = Field(ge=1, le=20)
    difficulty: Difficulty
    types: list[QuestionType] = Field(min_length=1, max_length=6)
    language: Language
    objective: str = Field(default="", max_length=1000)
    instructions: str = Field(default="", max_length=4000)

    @model_validator(mode="after")
    def check_types(self):
        if len(set(self.types)) != len(self.types) or self.count < len(self.types):
            raise ValueError("Select distinct types and allow at least one question per type")
        return self


class QuizProfile(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)
    enabled: bool = True
    count: int = Field(default=4, ge=1, le=20)
    maximum: int = Field(default=12, ge=1, le=20)
    difficulty: Difficulty = "standard"
    types: list[QuestionType] = Field(default_factory=lambda: ["multichoice", "shortanswer"], min_length=1, max_length=6)
    allowedTypes: list[QuestionType] = Field(default_factory=lambda: list(QUESTION_TYPES), min_length=1, max_length=6)
    language: Language = "fa"

    @model_validator(mode="after")
    def check_defaults(self):
        if (len(set(self.types)) != len(self.types) or len(set(self.allowedTypes)) != len(self.allowedTypes)
                or not set(self.types) <= set(self.allowedTypes) or not len(self.types) <= self.count <= self.maximum):
            raise ValueError("Question defaults must fit the enabled types and maximum count")
        return self

    def allows(self, options: QuizOptions):
        return self.enabled and options.count <= self.maximum and set(options.types) <= set(self.allowedTypes)
